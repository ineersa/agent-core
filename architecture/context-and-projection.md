# Context and projection

[Architecture](README.md) · [Request lifecycle](request-lifecycle.md) · [TUI](tui.md)

## System prompt and initial context

A run's history starts with one generated `system` message, followed by generated
`user-context` messages. `GeneratedContext` recognizes them by role and
`metadata.source`, and a refresh replaces only those messages and keeps the
conversation (`RefreshRunContextHandler`). `InProcessAgentSessionClient::buildContextMessages()`
builds the set when a run starts. Attach sends a rebuilt set with `AttachRun`, and
`SessionMaintenanceHandler` applies it as a `RefreshRunContext`. A new attach therefore
reads the current instructions, skills and agent definitions again, and recreates the
scratch directory when it is missing.

The system message comes from `SystemPromptBuilder::build()`:

- The base template is the first existing file of `{cwd}/.hatfield/SYSTEM.md`,
  `~/.hatfield/SYSTEM.md` and the built-in `config/SYSTEM.md`. An override replaces the
  template; the files are not merged.
- The template fills `{registered_guidelines}`, `{background_coordination}`,
  `{appends_part}`, `{date}` and `{cwd}`, and the run's own sections
  (`SystemPromptBuilder::SECTIONS`), which the caller builds for the run:
  `{hatfield_cli}` (`HatfieldToolsContextBuilder`, the CLI's instructions and the tools
  `hatfield tools` reaches), `{mcp_servers}` (`McpContextBuilder`, the configured
  MCP servers in scope, from configuration without connecting) and
  `{scratch_directory}` (`SessionScratchDirectory`). The first two are empty unless
  the run is on the `cli` surface with bash.
- `{appends_part}` holds, in order, `~/.hatfield/APPEND_SYSTEM.md`,
  `{cwd}/.hatfield/APPEND_SYSTEM.md` and the output of each prompt contributor
  registered with `registerPromptContributor()`, in registration order.
- An ACP client's system prompt, when the session has one, follows after a blank line
  in the same message. Each provider therefore receives one system message.

The `user-context` messages follow the system message, each with its `metadata.source`:

- `agents_context`: AGENTS.md files from `AgentsContextDiscovery`, the global
  `~/.hatfield` and `~/.agents` directories, then the directories from the working
  directory up to the filesystem root, the first match per directory.
- `skills_context`: the skills from `SkillsContextBuilder`, with their instructions and
  preloaded bodies.
- `agents_definitions_context`: the agent definitions the subagent tool can launch
  (`AgentsContextBuilder`).

Each is omitted when empty. Older sessions can still hold `code_mode_runtime`,
`mcp_servers`, `hatfield_tools` or `scratch_directory` messages, from before code
mode was removed and before the last three became system prompt sections; a context
refresh or compaction drops them.

Child runs do not use the parent template. `AgentPromptBuilder` builds their system
message from the definition body, followed by the child-safe harness in
`config/SUBAGENT_SYSTEM.md`. With `systemPromptMode: append`, it adds the rendered
`APPEND_SYSTEM.md` files and the prompt contributors of the child's allowed extensions;
`replace` omits them. The parent `SYSTEM.md` is never included
([agent settings](../docs/agents.md)). The child's harness gets its own sections:
its CLI listing and MCP servers follow its own tool set, and its scratch directory is
its parent's. Child runs also receive the `agents_context` and `skills_context`
messages, and an `agent_child_contract` message.

## Provider request

```mermaid
flowchart TD
    Instructions["System message, then user-context messages"] --> Context["Current canonical conversation context"]
    Context --> Retry["LlmRequestRetryExecutor<br/>bounded retry, cancellation polled between attempts"]
    Retry --> Hooks["TransformContextHookInterface loop<br/>for example OutputCapLlmTransformHook"]
    Hooks --> Validate["AgentMessageToolCallSequenceValidator<br/>fails loudly on broken call/result order"]
    Validate --> Resolve["ModelResolverInterface<br/>exact provider/model and reasoning"]
    Config["Catalog + defaults + user/project settings"] --> Resolve
    Resolve --> Convert["ConvertToLlmHookInterface<br/>ImageGatingConvertHook"]
    Convert --> Bag["AgentMessageConverter::toMessageBagForTarget()<br/>Symfony AI MessageBag"]
    Tools["Allowed per-turn tool schemas"] --> Describe["DynamicToolDescriptionProcessor"]
    Bag --> Describe
    Describe --> Prepare["PreparedInvocationPlatform<br/>ProviderRequestPreparer and compatibility shapers"]
    Prepare --> Providers["Provider built by SymfonyAiProviderFactory"]
    Providers --> Generic["generic: DurableResultConverter"]
    Providers --> ChatGPT["chatgpt: vendor OpenAIChatGPT factory"]
    Providers --> Grok["grok: GrokModelClient over Open Responses"]
    Providers --> Other["mistral, opencode-go builders"]
    Prepare -.->|"Failure"| Classify["LlmProviderErrorClassifier<br/>retryable PlatformInvocationResult"]
    Classify -.-> Retry
```

Catalog metadata does not enable providers; setup is manual. Each retry attempt runs
the whole `invokeOnce()` path again. Request-time
[history conversion](history-conversion.md) preserves canonical events while adapting
tool IDs and nonportable reasoning metadata for the target model. Image gating
replaces `image_ref` parts with text placeholders when the resolved model lacks image
support. Compaction changes model context separately from request conversion.

`AgentMessageConverter` keeps a worker-local bag between requests;
`ConversionCacheIdleSubscriber` evicts it when an idle Messenger worker has not used
it for 60 seconds.

## Transient stream versus committed history

```mermaid
flowchart LR
    Provider["Provider stream"] --> Adapter["LlmPlatformAdapter::consumeStream()"]
    Adapter --> Observer["LlmStreamDispatchObserver"]
    Observer --> StreamSubs["AssistantTextStreamSubscriber,<br/>AssistantThinkingStreamSubscriber,<br/>ToolCallStreamSubscriber"]
    StreamSubs -->|"Transient seq 0"| ConsumerOut["Consumer stdout pipe<br/>or in-process sink"]
    Commit["run_control transition commit"] --> Log[(events.jsonl)]
    Commit --> Publish["StreamingCommittedRuntimeEventStore<br/>finalized hot batch"]
    Publish --> Mapper["RuntimeEventMapper"]
    Mapper -->|"Committed events, consumer processes only"| ConsumerOut
    ConsumerOut --> Controller["ConsumerStdoutPoller<br/>controller stdout"]
    Controller --> Client["AgentSessionClient"]
    Client --> Poller["RuntimeEventPoller"]
    Poller --> Applier["TuiRuntimeEventApplier"]
    Applier --> Projector["TranscriptProjector facade"]
    Projector --> ProjSubs["ProjectionPipeline subscribers<br/>per event family"]
    ProjSubs --> Screen["ChatScreen updates"]
```

Stream subscribers listen for the exact delta class (`TextDelta`, `ThinkingDelta`,
tool-call deltas) plus `llm_stream.start` / `end` / `error`. They write to the
controller pipe only when stdout is a pipe; otherwise they use the in-process sink.

Committed events are mapped from the finalized in-memory batch after the canonical
append, not read back from `events.jsonl`. The mapper consumes `RunEvent`, not
`RunState`. Committed events are written to stdout only in consumer processes that set
`HATFIELD_CONSUMER_STDOUT_EVENTS`; the in-process sink carries transient deltas only.
`TranscriptProjector` wraps each runtime event in a
`TranscriptProjectionEvent` and dispatches it to family subscribers (assistant stream,
tools, HITL, compaction, run lifecycle, user messages and others) that mutate shared
`TranscriptProjectionState`. Canonical finalization completes streamed blocks;
`run.completed` removes orphaned tool-call blocks, marks assistant messages completed
and cancels pending questions, without creating another answer. Sequence-0 deltas
never become a replay source.

## Cold attach

```mermaid
sequenceDiagram
    participant TUI as TUI and AgentSessionClient
    participant Ctl as Controller
    participant Owner as run_control owner
    participant Spool as SessionBootstrapSpoolStore

    TUI->>Ctl: Attach command
    Ctl->>Owner: AttachRun
    Note over Owner: SessionMaintenanceHandler::attach() under the run lock
    Owner->>Owner: SessionBootstrapProducer::prepare()<br/>recover, then display or reconstruct state
    Owner->>Owner: Cancel outstanding questions if any, then RefreshRunContext
    Owner->>Owner: Extend display from each published event
    Owner->>Spool: seal() at the exact canonical cut
    Spool-->>Owner: Descriptor (cut, records, bytes, checksum)
    Owner-->>Ctl: bootstrap.available, emitted after lock release
    Ctl->>Spool: SessionBootstrapDelivery reads frames
    Ctl-->>TUI: bootstrap.frame ... bootstrap.end
    TUI->>TUI: TuiBootstrapAssembler verifies order, size and hash, then mounts
    TUI->>Ctl: Acknowledge exact cut
    Ctl-->>TUI: Canonical suffix after the cut
    Ctl-->>TUI: session.ready
```

Cold attach is owner-led: run control builds state and transcript together and
transfers sealed bootstrap frames. The TUI does not read the event archive and
construct a second execution state, and the mounted projector is untouched until the
transfer validates. The spool is disposable and private (directory `0700`, file
`0600`); it enforces a 4 MiB transcript-view budget and an 8 MiB / 2001-record
transfer budget, and sealing fails rather than truncating.

## Retention

Active observers advance their canonical cursor only after successful application.
A failed poll keeps the unapplied suffix and retries it; transient deltas remain
separate. Child live views (`SubagentLiveChildViewPoller`) replay the child snapshot
on every entry and reset their projector on exit or switch. Main transcript retention
follows successful compaction segments (`TranscriptProjectionState` advances a
retention floor on `compaction.completed`), not a fixed byte/row budget; only the
cold-attach transfer above is byte-bounded.

Sources: [LLM adapter](../src/AgentCore/Infrastructure/SymfonyAi/LlmPlatformAdapter.php),
[image gating hook](../src/CodingAgent/Tool/ImageProcessing/ImageGatingConvertHook.php),
[converter idle eviction](../src/AgentCore/Infrastructure/SymfonyAi/ConversionCacheIdleSubscriber.php),
[provider factory](../src/CodingAgent/Infrastructure/SymfonyAi/SymfonyAiProviderFactory.php),
[stream observer](../src/CodingAgent/Runtime/Stream/LlmStreamDispatchObserver.php),
[committed publication](../src/CodingAgent/Runtime/Stream/StreamingCommittedRuntimeEventStore.php),
[runtime mapper](../src/CodingAgent/Runtime/Protocol/RuntimeEventMapper.php),
[transcript projector](../src/CodingAgent/Runtime/ProjectionPipeline/TranscriptProjector.php),
[bootstrap producer](../src/CodingAgent/Session/Bootstrap/SessionBootstrapProducer.php),
[bootstrap spool](../src/CodingAgent/Session/Bootstrap/SessionBootstrapSpoolStore.php),
[bootstrap delivery](../src/CodingAgent/Runtime/Controller/SessionBootstrapDelivery.php),
[InteractiveMode](../src/Tui/Application/InteractiveMode.php),
[session runtime](session-runtime.md).
