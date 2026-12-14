---
builtin: true
description: Read when writing an extension that registers commands or prompts, runs exec or agent jobs, reads session events, or hooks compaction and lifecycle.
---

# Extension Runtime Capabilities

## Slash commands

```php
$api->registerCommand(
    new CommandDefinitionDTO(name: 'review', description: 'Review the current session', usage: '/review'),
    $handler, // ExtensionCommandHandlerInterface
);
```

`CommandDefinitionDTO(name, aliases = [], description = '', usage = '', acceptsArguments = false)`
describes the command. Handlers implement `ExtensionCommandHandlerInterface::handle(string $args,
CommandContextInterface $context): void`; `$args` is the trimmed text after the command name.
The context exposes only `notify(string $message, string $level = 'info')` with levels
`info`, `success`, `warning` and `error`.

Registration throws `InvalidArgumentException` when the name or any alias equals a name or alias
that is already registered, including every built-in command name and alias such as `resume`,
`r`, `q`, `quit`, `h` and `?`; the extension then fails to load. `code-review`, prompt-template
and `skill:` commands are added after extensions load and skip any name an extension already
registered at load time. A command registered later in the session (for example from a hook)
throws if its name equals one of those commands.

## Prompt contributors

`registerPromptContributor()` takes a `PromptContributorInterface`. Its `contribute(): string`
runs once per prompt build and its markdown is appended after static host append content;
return an empty string to contribute nothing.

## Exec

```php
$result = $api->exec()->exec(
    'git',
    ['status', '--short'],
    new ExecOptionsDTO(
        cwd: $api->getCwd(),
        timeout: 30,
    ),
);
```

No shell string evaluation. `ExecOptionsDTO` also accepts `env` (merged over the inherited
environment) and a `cancellationToken`. The inherited environment leaves out the Hatfield
session's internal variables (queue paths, transport DSNs, tool filters,
`HATFIELD_CWD`, `HATFIELD_APPROVAL_CHANNEL`, `HATFIELD_SCRATCH_DIR`, `HATFIELD_CONSUMER_STDOUT_EVENTS`,
`SHELL_VERBOSITY`, `LINES`, `COLUMNS`, `APP_ENV` and
`APP_DEBUG`); `HATFIELD_SESSION_ID`
stays. Pass a value in `env` when the command needs one of them. `ExecResultDTO` exposes `stdout`, `stderr`,
`exitCode`, `timedOut` and `cancelled`; check them rather than assuming success.

## After-turn commit hooks

`registerAfterTurnCommitHook()` runs when a turn reaches a stable committed boundary
(useful for checkpoints, indexes, side ledgers). Implement
`AfterTurnCommitHookInterface::onAfterTurnCommit(AfterTurnCommitHookContextDTO $context)`.
The context carries `runId`, `turnNo`, `status`, `effectsCount` and `events`: the committed
batch as `AfterTurnCommitEventSummaryDTO` (`seq`, `type`, `payload`, nullable `turnNo` and
ISO-8601 `createdAt`) — not private host services. Delivery is best effort; repair gaps
from `sessionEvents()` during recovery or compaction.

## Session-start hooks

`registerSessionStartHook()` takes an `AfterSessionStartHookInterface`; its
`onAfterSessionStart(AfterSessionStartHookContextDTO $context)` (carrying the session
`runId`) runs once when an interactive controller session starts,
before the event loop and before any turn. Use it for startup background work that must
call `dispatchExtensionAgentJob()` on the async extension_agent transport. The call throws a
`RuntimeException` when that transport is configured as `sync://`, so extension jobs never run on the caller thread.

## Run identity

`isTemporarySession($runId)` reports whether the root session of a run is a
temporary session, following persisted parent sessions and the operational
parent link of native children the same way as `isChildRun`. Runs of a
temporary session are temporary. Unknown identity throws, so a failed lookup
never reads as "kept": extensions that retain anything per session skip
temporary sessions, while their search and recall paths stay independent of it.

`isChildRun($runId)` returns true for a known named subagent, false only
for a known main run. Persisted sessions use the authoritative session registry;
native children use the operational relationship projection. No canonical transcripts are read, so it is suitable for hot hooks
and queued-job gates. Persisted main sessions remain identifiable during controller
startup, which clears disposable projections before invoking session-start hooks.
This also permits startup jobs to execute before run-control projection recovery.
Unknown identity or unavailable storage throws; never treat a failed lookup as
main-run permission. Recheck eligibility when a queued job executes as well as
when it is dispatched.

## Session events

`sessionEvents()` returns a `SessionEventReaderInterface`. `readRange(string $runId,
int $startSeq, int $endSeq): iterable` yields `SessionEventDTO` (`runId`, `seq`, `turnNo`,
`type`, `payload`, `createdAt`) with inclusive bounds; unknown or empty sessions yield
nothing, and read failures throw `SessionEventReaderException`. An empty `runId` or a non-positive `startSeq` or `endSeq` throws `InvalidArgumentException`; `endSeq < startSeq` yields nothing. Implementations may scan
the whole log: use it for recovery/compaction catch-up, not on every turn, and not as a
substitute for missing public APIs.

## Selected session and live events

`session()` returns a `SessionContextInterface` for the session selected in the
interactive process: `getSessionId()` (empty when none is selected),
`getSessionDisplayTitle()` (canonical picker title or `null`),
`getSessionEventsPath()` (absolute canonical `events.jsonl` path, or `null` when
no session is selected), and
`getBackgroundSnapshot()`. The snapshot has separate counts of nonterminal owned
subagents and background scripts, and the pending schedules (`ScheduleDTO`: ID,
interval label, recurrence flag and nullable next run time; no tools, arguments,
prompts or commands). A zero count means none; `null` counts or schedules mean
inventory is unavailable. Each call reads storage, so do not call it in a loop.
Other processes have no selected session.

`getContextUsage(): ?SessionContextUsageDTO` reports the answering model’s short
name during a live stream, otherwise the selected model’s short name (`model`).
`contextTokens` counts input tokens from the latest measured turn, not a live
estimate or cumulative total. `contextWindow` is null while a different model
answers. Unknown values are null. The DTO is in `Session\DTO`. No provider calls or transcript reads occur;
the result is null outside a matching selected interactive session.

`sendMessage(SessionMessageDTO)` delivers a model-visible message to the
selected session as a follow-up, the path of typed input: an idle or
cancelled session starts a turn, and an active one receives it at its next
safe boundary. While a question or approval is pending, the message stays
queued. It cannot answer or dismiss the request. Like typed input, it continues from a `/history` selection and
discards the turns after it. The model receives only `text`, as a user-role
message without prompt-template expansion; write it so the model can tell who
sent it. It is not human input and confers no authority. The transcript shows
it as a dimmed automatic message headed by `label` and the optional `preview`
(the first line of `text` when omitted), with the full text, `source` and `details` (an array whose values must be strings) in the expanded view. A blank `source`, `label`, `text` or
`preview` fails validation.

When the session cannot take the message, `sendMessage` throws
`SessionInputUnavailableException` and sends nothing: no session is selected,
the session has no agent run yet (it holds only standalone `!` shell
commands), or a cancellation is in progress. The TUI holds typed input in
those cases; an extension keeps the message and retries on a later
`SessionSelectedEvent` or turn event. Deliver from an `Amp\async()` fiber or
a timer, not from inside a listener.

To observe the selected session, implement Symfony's `EventSubscriberInterface`
on the extension class and subscribe to the data-only classes in
`Session\Event`. The host attaches the subscriber when it loads the extension.
CodingAgent dispatches these events only in the interactive process, from live
runtime observations and local interactive actions for the selected session:

| Event | When |
|---|---|
| `SessionSelectedEvent` | A new or resumed session is selected, or a draft obtains its session ID. A new run in the selected session does not select again. |
| `SessionClosingEvent` | A known end of the selected session: `reason` is `'graceful'` for normal quit or `'failure'` for a handled fatal failure; `lastError` is nullable and carries the fatal diagnostic when supplied. Not for draft, switch or reload. Signals or abrupt process exits may send no close event; detect those outside the app. |
| `SessionTitleChangedEvent` | The selected session's display title changed outside a turn, e.g. by `/rename`. Carries the new title. |
| `UserPromptSubmittedEvent` | A locally accepted chat prompt (`sessionId`, `text`), published before runtime dispatch or queuing. Includes the prompt given on the command line at startup; a launcher’s initial prompt is indistinguishable from the user’s. Excludes injected messages, replay, commands and input answers. Delivery to the model is not guaranteed. |
| `TurnStartedEvent` | A main turn started; internal model or tool steps of one response also start turns. `trigger` is `schedule` for scheduled work. |
| `TurnCompletedEvent` / `TurnFailedEvent` / `TurnCancelledEvent` | The main run completed, or a main turn or run failed or was cancelled. `TurnFailedEvent::errorMessage` is the nullable canonical user-facing `AgentEnd.error` diagnostic, passed through without further rewriting. It may already be redacted, control-normalized, and length-capped upstream; it is not necessarily raw provider text. |
| `AssistantMessageCompletedEvent` | A main assistant message completed. `text` is its full visible text, with separate text blocks joined by a blank line; empty for tool-only messages. |
| `ToolStartedEvent` / `ToolFinishedEvent` | A main tool execution started, or completed, failed, was cancelled or acknowledged. Tool inputs and results are not included. |
| `InputRequestedEvent` / `InputResolvedEvent` | A question or approval of the main run, or of the child named by `childRunId`, is pending or resolved. Match them by `requestId`. `InputRequestedEvent::$type` is `InputRequestTypeEnum::Approval` or `InputRequestTypeEnum::Question`. The request has nullable `toolName` and `arguments` for approvals or `question` and `options` for questions, when known. Options are ordered `{label: string, description: string}` records; boolean confirmations expose Yes and No. |
| `ChildExecutionStartedEvent` / `ChildExecutionEndedEvent` | A child run owned by the session started or ended. `sequence` is the child-local order. |
| `BackgroundJobStartedEvent` / `BackgroundJobEndedEvent` | A background job owned by the session (native owner `ownerRunId`) started or ended, also while the session is idle. |

Each event carries the session ID; canonical main-run events also carry the
event sequence. Bootstrap history, streaming deltas and other sessions are never
dispatched. A terminal main event does not prove that background work settled.

Listeners run synchronously on the interactive event loop: only record state,
and move I/O or slow work into an `Amp\async()` fiber or an event-loop timer.
A listener exception is logged and does not stop delivery of that event to other listeners or of later events.

## Compaction hooks

`registerBeforeCompactionHook()` takes a `BeforeCompactionHookInterface`;
`beforeCompaction(BeforeCompactionHookContextDTO): BeforeCompactionHookResultDTO` runs
synchronously before summarization. The context is scalar only: `runId`, `turnNo`, `trigger`,
token and message counts, prior-summary flag, custom instructions, model, thinking level and
a `requiredStartSeq`/`requiredEndSeq` coverage watermark (1 to the last committed
sequence). Return `continue()`, `cancel($reason)`,
`replaceSummary($text)`, or construct the DTO with `additionalInstructions` and JSON-safe
`metadata`. Do not reach into compaction internals.

## Agent runner and async jobs

- `agent()` → `AgentRunnerInterface`. `run(AgentCallRequestDTO $request): void` blocks until the call and its tool loop finish; failures throw. `contextWindow(string $exactModel): ?int` reads the configured window; treat `null` as a configuration error, not a default.
- `AgentCallRequestDTO` requires `model` (an exact configured `provider/model`; `@alias` forms are rejected), `sessionId`, `instructions` and `input`. Optional `tools` is a list of `AgentToolDTO(name, description, parametersJsonSchema, handler)` with an `ExtensionToolHandlerInterface` handler, available only to that call. Optional `correlationId` tags logs; `maxToolCalls` (default 50) bounds the tool loop.
- Optional `AgentCallRequestDTO::maxDurationSeconds` sets both Symfony HttpClient idle `timeout` and total `max_duration` for that call only. Omit it to keep the shared LLM client defaults.
- Optional `AgentCallRequestDTO::thinkingLevel` overrides Hatfield thinking for that call only (`off`, `minimal`, `low`, `medium`, `high`, `xhigh`, `max`). PHP callers migrating from strings should pass `Ineersa\Hatfield\ExtensionApi\Agent\ThinkingLevelEnum` cases, e.g. `thinkingLevel: ThinkingLevelEnum::Off` instead of `thinkingLevel: 'off'`. Configuration and wire values remain strings. Pass `null` or omit the argument to keep session/default reasoning. An explicit `Off` may add provider disable options only when the model catalog declares a supported `thinking_format` (for example `llama_cpp` → `chat_template_kwargs.enable_thinking=false`). Session/default `off` without this field does not add that flag.
- `registerExtensionAgentJobHandler($id, $handler)` + `dispatchExtensionAgentJob($request)` for asynchronous extension jobs. `ExtensionAgentJobRequestDTO(handlerId, payload = [], jobId = null, correlationId = null)` rejects non-JSON-safe payloads. The worker calls `ExtensionAgentJobHandlerInterface::handle(ExtensionApiInterface $api, array $payload, ?string $jobId, ?string $correlationId)` with its own process-local API.

Failures are bounded to the job/call; do not assume shared mutable memory across host processes.

## Related

- Tools/hooks: [extension-api-tools.md](extension-api-tools.md)
- TUI: [extension-api-tui.md](extension-api-tui.md)
- Overview: [extension-api.md](extension-api.md)
