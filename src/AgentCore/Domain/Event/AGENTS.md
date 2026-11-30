# Canonical events

`Domain\Event` defines canonical AgentCore event contracts (persisted run stream), not TUI/JSONL runtime events (`CodingAgent\Runtime\Protocol`).

## Ownership

- `RunEvent` — persisted event envelope
- `RunEventTypeEnum` — **source of truth** for all AgentCore event type strings (lifecycle, pipeline, compaction, linear-history metadata). Prefer enum cases over string literals.
- `EventFactory` — constructs typed events for handlers
- After commit, persistence goes through `PreparedTransitionEventStoreInterface::appendTransition()` (see `RunCommit`)
- After-turn hooks: `HookDispatcher` aggregates typed `HookSubscriberInterface` subscribers in registration order (no EventDispatcher bridge)

## Lifecycle stream (ordered core)

Retained lifecycle cases on `RunEventTypeEnum` use underscore wire values. `RunStarted`, `TurnAdvanced`, `LlmStepCompleted`, `ToolExecutionStart`/`ToolExecutionUpdate`/`ToolExecutionEnd`, `ToolBatchCommitted`, and `AgentEnd` provide the durable run boundaries; removed historical vocabulary is rejected during canonical event decoding.

Pipeline/compaction/history cases (`RunStarted`, `WaitingHuman`, `HistoryPositionSet`, `HistoryTailDiscarded`, compaction, etc.) live on the same enum — read the enum file for the full set. `ContextCompactionRequested` records a committed pre-LLM compaction request before its synchronous `CompactRun` effect, so replay can reject the already-consumed `AdvanceRun`. Do not maintain a second exhaustive catalog here.

Ordering constraints are enforced at each event write/commit call site. Example: for direct shell, CodingAgent's `ApplyShellCommandHandler` commits `tool_execution_start` before dispatching `ExecuteShellToolCall`; the shell worker has no event store and only posts `ToolCallResult`; `ToolCallResultHandler` then commits `tool_execution_end`, followed by `agent_end` for a standalone shell run.

`ToolCallAcknowledged` resolves a caller wait without claiming physical execution ended. Its payload uses the existing tool-result codec.

Generated context at an `AdvanceRun` boundary reuses `AgentCommandApplied` with `kind: append_message` and a `user-context` message. Unlike consumed mailbox commands it carries no `idempotency_key`: the surrounding advance/transition owns idempotency, and no mailbox receipt is finalized. Replay uses the same append-message reduction.

## Maintenance

`ContextRefreshed` records generated instruction messages on session attach. Replay
replaces only the generated context; conversation and compaction summaries remain.

When event types or subscriber contracts change, update this file and `../../Application/AGENTS.md` in the same change.
