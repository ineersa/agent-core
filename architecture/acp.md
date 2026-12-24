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
- The options of the process are one `AcpProcessOptions` value. `AcpCommand`
  validates `--model` and `--reasoning` with `ModelSelectionService` before the
  agent speaks, and `AcpAgentProcess::run()` hands the value to
  `HatfieldAcpAgent::bind()`. The draft of `session/new` stores what it says
  through the calls the draft of the TUI goes by (`SessionInitializer::initializeDraft`):
  the model given or the user's default, and the reasoning level as far as that
  model supports it. The controller reads the row when the first prompt starts
  the run, as it does for any session; a loaded session keeps its own values.
- `AcpCommand` sets `ToolFilterRuntimeConfig::$surface` to `direct` before startup,
  whatever `tools.surface` says. The surface travels as `HATFIELD_TOOL_SURFACE` in
  the controller's environment, which the controller, its consumers, a consumer
  that replaces one, and the child runs they execute read back as
  `ExtensionLoaderSubscriber` hydrates their filters; other commands keep the setting. On it every tool is a provider tool, so each
  call and approval reaches the client; bash gets no `hatfield` CLI owner and
  `CliToolCallHandler` refuses requests.

## Prompt-template commands

After successfully creating or loading a session, `HatfieldAcpAgent` defers a single
`available_commands_update` to the event loop. The SDK queues the response before
yielding, so its FIFO writer sends the response before this notification.
The existing `PromptTemplateService` catalog supplies names and descriptions; the
loader retains optional `argument-hint` frontmatter for the SDK input hint. Empty
catalogs send nothing, and discovery or notification failures are logged without
failing the session. No TUI catalog is used: skills, terminal-only commands and
extension slash commands are not advertised. Template expansion remains at the
existing runtime boundary; `/skill:<name>` expansion is terminal-only.

## One loop

The session client blocks while it boots a controller and otherwise yields
nothing on its own: `events()` is a non-blocking read. Every prompted or loaded
session therefore owns a 20 ms `EventLoop::repeat` that reads `events()` and
maps what arrived (`AcpSession::drain()`); it is cancelled when the session
fails or shuts down.

Session state changes only from loop fibers: the repeater, the prompt and load
handlers, and the question fibers. Reporting an update waits for the client to
take it, so other fibers run between two events of one read; a client that
reads slowly holds its session's read for that long. Reads never overlap, and
a prompt reads only once the read in progress ended. A controller boots
inside the blocking calls of the handlers. The client restarts
a controller that crashed inside `events()`, so that restart happens in the
read of the repeater and stalls the loop for the time it takes. The runtime
then offers its history view again (`session.restoring`, then `bootstrap.*`),
which the session acknowledges in every state, as while loading.

A restart during a turn ends that turn with an error instead. The controller
that ran the turn has exited, and the one that took over cancels its outstanding
questions inside the view it sealed before offering it, so no live event
reports how the turn ended. The session does not reconstruct that outcome from
the bootstrap spool (`SessionBootstrapSpoolStore`): it fails the pending prompt, takes the question the client still
has back, and stops its runtime, as after a failed run.

A controller that crashed between two turns is not mistaken for that: a
prompt reads the runtime once before its follow-up goes out, so the client
replaces the controller and the session acknowledges the view it offers while
the session is still idle, and the turn runs on the successor.

The prompt takes the session before that read, synchronously and until its
turn runs or its start failed: another prompt that comes meanwhile is refused
as it is for a running turn, and a `session/cancel` that comes meanwhile
reaches the turn once it runs.

The runtime of a session that failed stops right after the error of its turn
was answered, deferred out of the read that found the failure: that stop
blocks the loop for as long as the controller takes to exit.

## A turn

`session/prompt` sends the first prompt of a session through `start()` and a
later one as a follow-up message, the next message of an idle run as the TUI
sends it, after one read of the runtime, which waits for a read in progress to
end. The call awaits a future that the terminal runtime event completes:

| Runtime event | ACP result |
|---|---|
| `run.completed` | `stopReason: end_turn` |
| `run.cancelled` | `stopReason: cancelled` |
| `run.failed` | A JSON-RPC error carrying the original message; the runtime of the session stops and the session refuses further prompts until `session/load` replaces it |

`turn.cancelled` only reports the aborted LLM step before `run.cancelled`, so
it does not end a turn.

The prompt is answered with an error the same way by every event after which
no end of the turn can come:

| Runtime event | Why the turn cannot end |
|---|---|
| `session.restoring` while a turn runs | The controller that ran the turn has exited and nothing reports its outcome |
| `command.rejected` for the follow-up or for an answer | The controller refused to dispatch it at its protocol level; the run was never told |
| `status.updated` with a rejected follow-up | The runtime refused the command the turn was started with |
| `status.updated` with a rejected answer | The runtime refused the answer and keeps waiting for the one it asked |
| A fatal `protocol.error` | The controller stops |

A `command.rejected` for any other command strands nothing, a turn goes on
after a refused cancel, and is logged with the controller's reason.

`session/cancel` is the cancel of the session client, for a running turn; one
that comes while a prompt is still starting reaches the turn once it runs.

### A turn nobody prompted

The runtime also runs a turn that no prompt asked for: background work ended
and its completion continues the run. `AcpSession` keeps one fact for it,
`continuing`: a turn of the run is running that is not the prompt's. It is set
when a `turn.started` is handled and the message of the pending prompt was not
taken yet, with no prompt pending or with one pending, so it covers a
continuation that started before the prompt was sent and one that started in
the instant after it. It is cleared at the next stop reason or failure, whether
or not a prompt is pending by then, and when the session ends; left set, it
would send a later `session/cancel` to a runtime that runs nothing. At a
`turn.started` handled with no prompt pending, the first of a continuation, the
session pushes one `notice` (info), "Background work finished, the agent
continues by itself", with the text of the `model.notification` the runtime
reported right before, when there was one. A run that calls a tool starts a
turn per step, so the steps after the first are not announced. The updates of
the turn are mapped like those of any other.

A prompt that comes meanwhile is a follow-up like any other, and the runtime
keeps its message for the next boundary of the turn. The session keeps
`promptSubmitted`: true from the start for a prompt that starts the run, whose
message rides in the start of the run and is never reported as submitted, and
set by the first `user.message_submitted` handled while a follow-up is pending,
whatever its text. The text is not compared: the runtime expands a prompt
template before it reports the message, and what it appends by itself is
reported as a notification. Both markers are cleared where the turn of the
prompt ends, not where the prompt is answered: one read can hold the end of the
prompt and the `turn.started` of the next turn, and the whole read is handled
before the prompt's own code runs again. `run.completed` ends the prompt unless
`continuing` is set and the message was not taken: then the end is of a turn
nobody prompted, the prompt stays pending, and the turn of the prompt follows.
`run.cancelled` and `run.failed` end the prompt whenever they come.

`session/cancel` reaches such a turn as it reaches a prompted one. Asked while
the runtime has not taken the message of the pending prompt
(`cancelWhileQueued`), it makes the runtime refuse that message when it takes
the cancel ("Rejected because cancel command was accepted.") and then cancel
the run. That refusal reaches the session as a `status.updated` that carries
`agent_command_rejected` for a follow-up, which
`AcpEventUpdateMapper::commandRejected()` maps to the failure of the prompt
with `refusedFollowUp` set. The session logs it, as the runtime refused the
command, instead of failing the prompt, and the `run.cancelled` ends the
prompt.

A failure that arrives with no prompt pending would reach nobody: the client
gets a `notice` (error), "The agent failed as it continued by itself", with
the original error first, and the session then fails as it does when a
prompted turn fails, so `session/load` replaces it.

## Runtime events to session updates

`AcpEventUpdateMapper` maps one event at a time; `AcpToolCallTracker` announces
each tool call of the turn once and accumulates its arguments and output, and
`AcpStreamTracker` counts what was streamed of each text and thinking block,
per block and per message. Every update that refers to a tool call follows its
announcement: the completion of a call's arguments announces the call itself
when nothing did, because the buffer drops the announcement of a call once its
arguments complete it.

The client reads the controller through `RuntimeEventPerRunCompactBuffer`,
which drops the deltas of a block once its completion was buffered before the
read. A completion therefore delivers what was not streamed: nothing when the
streamed text is the beginning of the completed one, the whole text otherwise.
The stream of a message and its completion reach the client by two routes whose
order is not kept, so what the stream printed can arrive after the completion,
even after the run ended. The tracker closes a message once its completion was
reported: a piece of it, or the completion of one of its blocks, that arrives
later sends nothing.

| Runtime event | Session update |
|---|---|
| `assistant.text_started`, `assistant.text_delta` | `agent_message_chunk` |
| `assistant.thinking_delta` | `agent_thought_chunk` |
| `assistant.text_completed`, `assistant.thinking_completed`, `assistant.message_completed` | The part of the text or thinking that was not streamed, as the same chunks |
| `assistant.message_completed` with a token count | Also `usage_update`, after the text: the `input_tokens` of the answer and the window of the session's current model, as the footer of the terminal has them. A history replay ends with the same update |
| `assistant.message_failed` | `notice` (error) with the original text |
| `tool_call.started` | `tool_call`, titled with the tool name or the command or path it acts on |
| `tool_call.arguments_completed` | `tool_call_update`: the raw input and the final title |
| `tool_execution.started` | `tool_call_update`: `in_progress` |
| `tool_execution.output_delta` | `tool_call_update`: the output accumulated so far |
| `tool_execution.completed`, `failed`, `cancelled`, `tool_call.acknowledged` | `tool_call_update`: the result and the final status |
| `tool_execution.completed` carrying `refused` | The same update with the status `failed`: a hook that refuses a call does not fail it, it answers it with the refusal as its result, and the runtime marks that result `refused` because its text alone cannot tell a refusal from what a call that ran answers. The content is the refusal as written. The stored result keeps the mark, and `session/load` replays it the same way; a result stored before the mark was kept is replayed as completed |
| `human_input.answered` | `tool_call_update`: the answer completes the call that asked |
| `llm.request_retrying` | `notice` (warning) with the provider's reason |
| `protocol.error` | A `notice`, or the failure of the turn when the error is fatal |
| The first `turn.started` of a turn nobody prompted | One `notice` (info) that the agent continues by itself, with the text of the notification reported right before |
| A failure with no prompt pending | A `notice` (error) with the original error, then the failure of the session |
| `status.updated` carrying a rejected follow-up or answer | The failure of the prompt turn with the rejection reason; a follow-up refused because the session asked for a cancel is logged instead |
| `session.restoring`, `command.rejected` | The failure of the turn, or nothing; see above |
| Compaction, child runs, background work, other status traffic | Nothing |
| `model.notification` | Nothing of itself; it is the text of the notice of a turn nobody prompted when one follows right after |

A `notice` goes to the client as one only when it advertised
`clientCapabilities.session.notices` (`AcpClientCapabilities`, read at
`initialize`). A client that did not gets what the notice says as an
`agent_message_chunk`.

## Questions and approvals

A `human_input.requested` event is answered through the client from its own
fiber, so the other events of the run keep flowing (`AcpQuestionMapper`). The
runtime takes answers in the order of its questions and refuses any other, so
one question is with the client at a time: the next one is asked once
`human_input.answered` reported that the answer of the one before was applied.
A question id is not unique in a run: two requests that share one are two
questions, each asked and answered in turn. The requests the client holds are
kept by question id (`AcpSession::$openQuestions`), and the cleanup of a
request leaves the entry alone once another request took it, so a question
asked under the id of one taken back can be taken back too.

A subagent's question is asked the same way. The run of the session reports
the subagent behind one of its calls as waiting for a human (`subagent_progress`
on a `tool_execution` delta, which carries the subagent's run id and name).
From then on the session reads that run's events after its own, on from where
the last read ended, and takes the `human_input.requested` events it finds
there in the same queue as the session's own. Within one poll the session's
own questions come before those of the subagents, and the subagents in the
order they were first reported waiting. The request names the session,
the only run the client knows, and says which subagent asks where the terminal
puts its header; the answer is sent to the run of the subagent
(`AcpPendingQuestion::runId`). A subagent the run reports as ended is
forgotten and its questions are withdrawn, and none is read once the turn
ended. The report that a subagent waits is not replayed, so one that already
waits when a session is loaded is not asked.

Where the session forgets a subagent, at that report and at the end of a
turn, it reads what the run reported and drops it
(`AcpSession::dropWhatSubagentReported`). The process client keeps the
question of a run until the run is read, so what the session did not read
would be found by the next read of that run: when a run is resumed under the
same id and waits again, the question of its run before is asked first, the
runtime waits for no such request and ignores the answer without a word, and
the question behind it is never asked. A client that gives what a run reported
after a sequence is read on from where the last read of that run ended
(`forgottenSubagents`). A session that fails or closes drops nothing: it takes
no turn that could read what is left, and a read there would restart a
controller that died. The session takes its own read whole before it handles
an event of it, because that read of a subagent's run is made in the handling:
the process client loses an event it buffers for a run while the read of that
run is suspended.

Only the read of a subagent's run is guarded: a run that cannot be read is
read again on the next poll and the failure is logged once, and the turn is
not failed by it. What was read is handled like the events of the session
itself, so an answer to a subagent that cannot be handed over ends the turn
with its error, and so does a refusal of that answer, whether the controller
reports it at its own protocol level or the runtime as a status update
carrying its rejection (`AcpEventUpdateMapper::refusedAnswerOfAnotherRun`).
The refusal of any other command of that run decides nothing. Once the turn
failed, no other subagent is read for that turn.

A failure of a turn nobody prompted is told to the client there as the end of
a run is (`AcpSession::recordFailureOfATurn`), whether it comes from the run
of the session, from the question of a subagent, or from the controller, which
reports a turn interrupted by the controller that took over or refuses the
command of the turn at its own protocol level: a prompt carries its own error,
and a session that failed already is told nothing twice. A turn the agent
started by itself does not make the session `Running`, so `handle()` reads such
a report as the end of that turn on `continuing` as well. Two failures still
fail the session telling nobody, and are known gaps: a poll that fails
(`acp.session.poll_failed` in `AcpSession::drain()`), whose notice would be
wrong while the session is idle, and a view the runtime offers that cannot be
acknowledged.

A subagent's run is observed while the session waits for it, from the report
that it waits until the session forgets it (`beginObservingChildRun`,
`endObservingChildRun`). The process client keeps the durable events of a run
nobody observes only while they are protected controls, and the runtime's
refusal of an answer is a durable status update: without the observation the
second shape of the refusal would never reach the session. Of everything else
an observed run reports the session takes nothing.

| The event carries | The client is asked | The answer sent to the runtime |
|---|---|---|
| `continuation_kind: tool_call`, a tool approval | `session/request_permission`, one option per approval wording | The chosen option, or `Cancelled by user` |
| Any other question, from `ask_human` | `elicitation/create` with mode `form` and one required `answer` property | The accepted value, or `Cancelled by user` |

A declined, cancelled or malformed form answers `Cancelled by user`, and so
does an accepted empty string: the controller refuses an empty answer and
applies nothing, so the run would wait for it for good. The string property of
the form has `minLength: 1`, so a client that goes by its schema sends none.

The runtime must not wait for an answer that is never asked for: a question no
ACP request can carry, an approval without options or an answer schema of
another type than boolean and string, is answered `Cancelled by user` without
asking the client.

An answer the runtime cannot be given ends the turn with the error: when the
client's answer could not be written to the controller, or the controller
refused to dispatch it.

`initialize` reads whether the client advertises form elicitation. When it does
not, and the tool is registered, `ask_human` is added to the excluded tools of
`ToolFilterRuntimeConfig` before the first session client spawns, so the controllers of the connection and their child runs hide
the tool through the tool filter's argv and environment.

## History

`session/load` attaches a resumable session and replays its conversation once
`session.ready` reports it attached: `transcriptAtPosition(id, null)` reads the
current history through `TranscriptProjector`, and `AcpHistoryReplayer` maps
user and assistant messages, thinking and tool calls to updates. Questions,
approvals and notices belong to the moment and are not replayed; a tool call
that ended by asking the user is replayed without a result.

While the session attaches, an error the runtime reports about it fails the
load with the original message: the controller emits a non-fatal
`protocol.error` when the attachment times out or fails, after which no
`session.ready` comes, and a `command.rejected` when it refuses the resume.
The session is then failed, so `HatfieldAcpAgent::loadSession` does not keep it:
a second `session/load` attaches a new session to the stored one.

### A session that is open

`HatfieldAcpAgent::loadSession()` answers the load of a session the registry holds with
`AcpSession::replay()`, on the runtime it has: nothing is attached. The servers of the request are
compared with those the session was given, by name and whatever the order of their variables or
headers, and a system prompt with the stored one; others are refused in a message that names no value.
A session that is still loading is refused, and one that failed is replaced as before.

Two things keep live updates and the replay apart:

- The replay takes the place of the read in progress (`AcpSession::$reading`), after the one before it
  ended. Pushing waits for the client, and the repeater and a prompt that comes meanwhile find the read
  taken: no event is handled before the replay ended.
- The replay ends with the last event the session handled (`$reportedSeq`, given to
  `SessionTranscriptProvider::transcriptAtPosition()` as `throughSeq`). `run_control` stores an event before
  the controller's pipe delivers it, so the store may be ahead: what it holds beyond that point is read
  from the pipe after the replay. Each stored event reaches the client by one of the two ways.

The trackers of the turn stay as they are. A message is stored when it is complete, so the replay of a turn
lacks the one that streams, and the stream goes on from where the client was. `AcpHistoryReplayer` shows a
call without a stored result as `in_progress` while a turn runs, since its end follows, and the session
notes it as announced: the stream may bring its announcement or its arguments later than its start.

## Model and reasoning effort

`session/new` and `session/load` answer the session's `configOptions` from
`AcpConfigOptionMapper`: one select for the model, one for the reasoning effort.
Both are read for the session each time: the models through `ModelSelectionService`,
the rest through `ModelResolver`. The models are those of the TUI's picker
(`getOrderedModels()`, favorites first). The efforts are those a client can set
(`ModelResolver::getSettableReasoningLevels()`): the levels that the runtime's clamp
(`clampReasoningLevel()`, which every model request passes the stored level through)
leaves unchanged for the session's model, so the level set is the level the request is
resolved from; a model that does not run with thinking levels has `off` alone. The
current model is the one the session runs on: its stored model while the catalog still
offers it, otherwise the user's default. The current effort is `getDisplayReasoning()`,
the stored level as the same clamp leaves it, so it is always one of the offered levels
and a client never sets a level other than the one it shows. The TUI's cycling list
(`getSupportedReasoningLevels()`) is another list and is not used here. The option ids
are `model` and `effort`: Hatfield 360 reads them by name.

`HatfieldAcpAgent::setSessionConfigOption()` finds the session in the
`AcpSessionRegistry` and calls `AcpSession::assertCanChangeConfiguration()`
first, so a failed session answers with its own error and a loading one is
refused. The model is validated as the TUI validates it, and the effort must be
one the `effort` option offers; a refused value changes nothing. The SDK's reader
gives a request that names a string value its value-id variant when no variant
knows its type or it has none, as the schema says of that variant, and keeps one
that fits no variant as it came: the handler refuses that one with the reader's
reason beside the shape the method takes. A request typed `boolean` is read by
the boolean variant alone, and the SDK refuses it, before the handler, when its
value is missing or not a boolean. An accepted value goes through
`ModelSelectionService::changeModel()` or `changeReasoning()`
with `writeDefaults` false: they write the session row alone, and skip the
user's settings and the `AppConfig` sync, which the TUI's callers keep. No
process is told: the controller resolves the model and the level from the row
at every model request (`SessionAwareModelResolver`), so the change holds from
the next request. No agent capability is advertised and no `config_option_update`
is sent; the response carries the whole list.

A member the SDK types as one that may hold a null the peer wrote is read by what
it holds, never by whether it is null: the SDK keeps such a null apart from an
omitted member, and neither is a capability, the answer of a form, a system prompt
or the description of a notice.

## Client system prompt

A client's system prompt is a property of the session, not of the process.
`HatfieldAcpAgent` reads `systemPrompt` at `session/new` and `session/load`
(`clientSystemPromptOf()`: append mode, or override where [isolated sessions](#isolated-sessions)
are offered, and text blocks only, the blocks joined by
newlines) and stores the text in the session row,
`hatfield_session.client_system_prompt`. At `session/new` the agent writes it
through `HatfieldSessionStore::updateMetadata()` once the session is registered. At
`session/load` the agent hands the text to `AgentSessionClient::attach()`, and the
session client stores it through the same `updateMetadata()` once it owns the
session and before the session is attached: `JsonlProcessAgentSessionClient` after
its controller reported `runtime.ready`, which a controller does only after it took
the lock of the session, so a load another live process refuses stores nothing and
the session keeps the text it ran with; `InProcessAgentSessionClient` before it
builds the context of the attach. A load without the field writes nothing, so the
stored text stays. The text is read and refused before anything is created or
attached, and before a failed session of the connection is replaced at a load. The
capability is advertised as `systemPrompt: {}`, which names no mode besides append, except by a process that offers isolated sessions.

The text is used at one point, `InProcessAgentSessionClient::buildContextMessages()`.
It is read with `HatfieldSessionStore::findClientSystemPrompt()`, a scalar query that
bypasses Doctrine's identity map as `findModelMetadata()` does, because the
controller process must see the write the ACP process made. The client's text is
appended to Hatfield's own system prompt inside the same `system` message, after a
blank line, so every provider still receives one system message: the generic
completions wire carries two consecutive system entries as they are, which the stock
Qwen and Llama chat templates reject, and a join at the conversion would have had to
match each vendor contract. One message also leaves the rule for what is context unchanged:
a context refresh replaces Hatfield's text and the client's together.
The method serves `start()` and `attach()`, so the text is read again whenever a
runtime attaches, in a restarted controller too. A history selection keeps the
context the session held before it: `SessionMaintenanceHandler::select()` takes
`GeneratedContext::current()` of the loaded run and, after `HistorySelectionService`
rebuilt the position, gives that context back through the same `RefreshRunContext`
refresh an attach makes, under the owner lock. Both refreshes are committed with
the after-turn hooks off: attaching and selecting are maintenance, not turns, so
no after-turn work such as automatic compaction runs on them. The rebuild of an
earlier position holds the context of its own turn, and the `context_refreshed`
written at the selected turn is retained with it, so a runtime that later
recovers the session there finds the same. `JsonlProcessAgentSessionClient`,
`HeadlessController` and the runtime protocol do not change: the controller process
runs this same in-process client, so it builds the system message itself when it
starts or attaches the run, as the terminal does for a session it resumes. Only this
client builds the main agent's system message; forks and subagents build their own.
The text is client content and is never logged.

## Isolated sessions

An isolated session is one whose client system prompt was given in override mode: its model
receives the client's text as the one system message and the prompt as the one user message,
and nothing else. It is offered by a process, not negotiated per session: `AcpCommand` sets
`AcpProcessOptions::$isolation` when the process runs with `--temporary` and `--tools=none`
alone, and `HatfieldAcpAgent::initialize()` then advertises
`systemPrompt.mode.override._meta["hatfield.isolation"] = {"version": 1}`; any other process
advertises `{}`. `clientSystemPromptOf()` accepts `override` only where it is offered and only
at `session/new`; `session/load` refuses it in every process, and a temporary process refuses
the load first. An override with a non-empty `mcpServers` is refused before the session exists.
The session is stored with `hatfield_session.client_system_prompt_override`, written beside the
text by the same `updateMetadata()`, and every guard reads it through
`HatfieldSessionStore::isIsolated()`, a scalar query that bypasses the identity map as
`findClientSystemPrompt()` does, because the controller process must see the ACP process's
write. Child runs have no row, so they are never isolated.

There is one small guard per place content could reach a provider or an extension, each
reading the same flag, and no layer over them:

- `InProcessAgentSessionClient::buildContextMessages()` returns the client's text alone as the
  system message: no Hatfield system prompt, `SYSTEM.md`, `APPEND_SYSTEM.md`, project
  instructions, skills, agent definitions or extension contributors are built. `startWithContext()`
  does not expand a prompt template, and neither it nor `attach()` initializes MCP for the run.
  The process has no tools, so the request carries no tool definitions.
- `AutoCompactionHookSubscriber` and `ContextBudgetReminderHookSubscriber` prepare nothing for
  the run, and `ExtensionAfterTurnCommitHookSubscriber` and `ExtensionSessionStartHookSubscriber`
  call no extension hook. `CodingAgentPreLlmCompactionGuard` never compacts an isolated run, so no
  before-compaction hook and no summarising model is called for it. An isolated turn makes one
  model request, unless the model returns a tool call: none is offered, so `ToolExecutor` refuses
  it, and the run asks the same model once more with its own call and the refusal. That second
  step has an earlier `llm_step_completed`, which is why the pre-LLM guard needs its own check;
  no other model receives anything.
- `JsonlProcessAgentSessionClient::selectForExtensions()` never selects an isolated session for
  `ExtensionSessionEventPublisher`, at a start, an attach or a shell run. The publisher is
  therefore never given an isolated session, and `publish()` drops every event of a run it
  has not selected: no extension sees the session, its prompt, its title or its events, so the
  Hatfield 360 status forwarding and mail never see it either.
- `ExtensionToolRegistryBridge::notifyOwner()` refuses a notification to an isolated run with
  `IsolatedSessionNotificationRefusedException`, logged at info as an intentional refusal with
  the run id and no identity or text. A notification would start a turn nobody prompted.
- `HatfieldSessionStore::deleteStoredSession()` dispatches no `SessionDeletedEvent` for an isolated
  session, so `ExtensionSessionDeletedHookSubscriber` calls no deletion hook: observational memory's
  would send the session id and project path to its librarian. The flag is read from the entity
  inside the deletion transaction, after its refresh and before the row is removed; a check in the
  subscriber would come after the row is gone. `ControllerSessionShutdownEvent` is still dispatched:
  it is core cleanup, and no extension listens to it.
- `HatfieldAcpAgent` advertises no prompt templates to an isolated session and refuses, with
  `invalid params`, a prompt block that is not text and a prompt whose mapped text is empty,
  before `AcpSession::prompt()` is called, so an empty prompt does not use up the session.
  `AcpSession` takes one prompt: a `prompted` flag is set once `assertCanPrompt()` accepted the
  first, and a later prompt, concurrent or after the first ended, is refused with
  `invalid params` (`-32602`), the code `assertCanPrompt()` uses for a prompt the session cannot
  take. The session does not fail.

The session name derived from the prompt is stored in the row and deleted with it; it is
not logged. Deletion is the temporary session's: the row, the session directory and the
scratch directory are removed when the client disconnects, as any deleted row or file is,
without overwriting.

## MCP servers of the client

The MCP servers a client gives a session ride the route of the client system prompt
to the process that connects them, and to its replacement when that process is
replaced.
`HatfieldAcpAgent::clientServersOf()` reads `mcpServers` at
`session/new` and `session/load` and turns each `McpServer\Stdio` or `McpServer\Http`
into an array in the shape of a configured server (`clientServerDefinition()`:
`env` and `headers` as name to value, `_meta["hatfield.timeoutMs"]` as `timeoutMs`), validated through
`McpConfigLoader::hydrateClientServer()` as a configured one is. That includes the
refusal of a definition with neither `command` nor `url`, which the files get when
they are validated. For a stdio server the loader sets the variables of the client
over the default environment of a stdio child (`HOME`, `LOGNAME`, `PATH`, `SHELL`,
`TERM`, `USER`: the names the MCP SDKs give by default), so that `npx` is found;
the `env` of a configured server is the whole environment of its child instead, and
a client server given no `env` inherits ours as that one does. Refused with a
reason: an `Sse` server, since
`McpTransportTypeEnum` has no transport for it; an `UnknownMcpServer`, read again as
a stdio server for the SDK's own reason; and the name of a server configured for the
directory of the session (`McpConfigLoader::load()`), so a configured server is never
replaced from outside; and a name that is a whole number, which PHP keeps as an
integer and not as a name: the servers of a run are kept by name, as the keys of an
array. The capability is advertised as
`McpCapabilities(http: true, sse: false)`.

The taken servers are state of `AcpSession`. A load hands them to
`AgentSessionClient::attach()`; the first prompt of a draft hands them to
`StartRunRequest::$mcpServers`. `JsonlProcessAgentSessionClient` puts them in the
`mcp_servers` key of the payload of the `start_run` and `resume` commands, leaving a
command without them as it always was, and remembers them so that the `resume` it
sends after replacing a crashed controller carries them too. The controller's
`StartRunHandler` and `ResumeHandler` read the key and pass it to
`InProcessAgentSessionClient`, which hands it to `McpInitializeSessionCommand` through
`McpSessionLifecycleDispatcher::dispatchInitialize()`.

`McpInitializeSessionHandler` adds the servers to the configured ones of the run;
`McpInitializeSessionHandler::clientServersOf()` validates each again with
`McpConfigLoader::hydrateClientServer()` and refuses a configured name again,
because the command is the boundary of the consumer. `McpConnectionManager::discover()`
connects them after the configured ones through its one loop, so partial catalogs,
failures and `disconnectAll()` treat them as any other server
([MCP lifecycle](tools-and-mcp.md#mcp-lifecycle)). `McpConnectionManager` keeps
their definitions per run, because `reconnectServer()` reads the files otherwise:
the call after a failed one, and a call from a child run, connect the server again,
and `disconnectAll()` forgets them with the run. Nothing of them is written beyond
the hand-over: `McpInitializeSessionCommand` carries them across the session's
command queue to the `mcp` consumer, which deletes a message once it has taken it,
and a session that another front-end continues initializes the MCP of its
controller without them.

The catalog marks each entry the client gave (`McpServerCatalogEntryDTO::$client`, set
by `McpToolCatalogBuilder::build()` from the handler's client server names, partial
catalogs included). That mark, not the absence from the files, is what makes a server
the client's: `AgentMcpToolsResolver` gives children such a server as an `all` one, and
`McpServerToolAvailability` hides from the parent the tools of an unmarked server no
file configures any more, as it hides a `specific` one, until the catalog is written
again. Before starting or attaching a run, `McpSessionStartup` replaces the old
catalog with an empty snapshot: even a client server given again under the same
name may have different tools. The [startup deadline](tools-and-mcp.md#mcp-lifecycle)
keeps the first request from racing the new discovery. Client servers appear in no `<mcp_servers>` section, which is built
from the configuration: they are `direct`, and their tools are declared directly, with
their schemas.

A consumer launched in place of one that ended is a new process and holds none of
them, so the controller gives them to it: `ConsumerSupervisor::launch()` tells the
controller after every launch (`onConsumerLaunched()`, once the consumer is the
supervisor's), and the controller has
`McpSessionLifecycleDispatcher::dispatchInitializeAgainForAReplacedConsumer()` send
the initialize of each run that was given servers again, with the reason
`worker_replaced`. That connects them, and the configured servers of the run, again
and writes the catalog again. The first launch finds no run and sends nothing. The
dispatcher is where the controller keeps the definitions, in memory, for as long as
it lives.

A refusal is a `Notice` the agent hands to `AcpSession::tell()`. It is said when the
session is first prompted, before anything else the turn reports, and once: a
`session/update` sent while `session/new` or `session/load` is still being answered
would name a session the client was not told of yet, as that answer is written only
once the request is handled. Each refusal is logged as `acp.client_mcp_server_refused`
with its reason, never with a value the client sent, and with the session where the
request names one: a load does, and at a `session/new` nothing exists before the
servers are read.

## Shutdown

`run()` ends when the client disconnects, after the SDK answered the handlers
still running. `AcpAgentProcess` then shuts every session down: one that was
never prompted has its draft deleted, the others stop their controller through
the session client, which waits for its exit. Sessions, controllers and
consumers are children of the ACP process, so nothing outlives it.

`session/close` (`AcpSession::close()`) ends one session the same way, with its work
cancelled first. It cancels the running turn as `session/cancel` does and waits up to 5
seconds for the runtime to report its end, so that the run is stored as cancelled and a
later load finds no turn to go on with. It then stops polling, lets the read or the
replay in progress end, answers a prompt that is still pending as `cancelled`, and calls
`shutdown()`. The controller releases the lock of the session before it exits and the
session client waits for that exit, so the answer to the close means the session is
free. A prompt that is still starting has not reached the runtime: it finds the close
and is answered as `cancelled`. Every close of a session waits for the same one, and the
agent takes the session out of the registry only after it.

`session/delete` (`HatfieldAcpAgent::deleteSession()`) closes the session in the same way
when the process holds it, and goes on only when that succeeded. It then takes the
session-owner lock without waiting (`ControllerSessionOwnerLockStore::resource()` names it for
the controller too), and with it held calls `HatfieldSessionStore::deleteSession()`, the call
of the session picker, which also tells the extensions. A lock that is taken means a controller
runs the session, in the terminal or for another client, so the request is refused; one held
here keeps a controller from starting on the session until it is gone. A process that is just
starting or resuming the session holds no lock before its controller is up, so a deletion in
that moment is not refused, nor is one in the session picker. The row is deleted before the
files; a request repeated after those could not be removed finds the directory without a row
and removes it. The store is the
project's own (`.hatfield/state.sqlite`), so no session of another project is found in it. A
draft or a temporary session of another process has no such lock while no controller runs: it is
answered as unknown, as a load finds none, and ends with its process.

A controller gives its consumers 5 seconds in all to exit. A consumer that is told to stop
while it still starts remembers the signal and stops as soon as its worker exists
(`LlmFiberConsumeCommand`, as Symfony's own command does). An MCP consumer that waits for a
server that does not answer takes the whole 5 seconds and is killed, so a disconnect or a
close can take that long.

With `--temporary` every draft is created temporary, and `session/load` is
refused with `invalid params` before anything is attached or created. A
temporary session is deleted once its controller stopped
(`HatfieldSessionStore::deleteSession`), the end path `AgentCommand` takes for a
temporary session, since its controller wrote into its directory.
`SessionClosingEvent` is not published on the way: no ACP session can reach the
event publisher of its session client, which the client owns.

Sources: [AcpAgentProcess](../src/CodingAgent/Acp/AcpAgentProcess.php),
[HatfieldAcpAgent](../src/CodingAgent/Acp/HatfieldAcpAgent.php),
[AcpSession](../src/CodingAgent/Acp/AcpSession.php),
[AcpEventUpdateMapper](../src/CodingAgent/Acp/AcpEventUpdateMapper.php),
[AcpQuestionMapper](../src/CodingAgent/Acp/AcpQuestionMapper.php),
[AcpStreamTracker](../src/CodingAgent/Acp/AcpStreamTracker.php),
[AcpClientCapabilities](../src/CodingAgent/Acp/DTO/AcpClientCapabilities.php),
[AcpConfigOptionMapper](../src/CodingAgent/Acp/AcpConfigOptionMapper.php),
[AcpProcessOptions](../src/CodingAgent/Acp/DTO/AcpProcessOptions.php).
