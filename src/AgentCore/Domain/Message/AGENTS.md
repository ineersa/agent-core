# Messages

Immutable bus payloads and owner-local processor messages under `Ineersa\AgentCore\Domain\Message`.

## Taxonomy (current)

**Command / result payloads** (orchestration; most route to transport `run_control` on `agent.command.bus`):

- `StartRun`, `ApplyCommand`, `ApplyShellCommand`
- `LlmStepResult`, `ToolCallResult`, `CompactionStepResult`
- `CompleteDeferredToolCall` (deferred completion; identity from durable record)
- `CommitSubagentProgress` (frozen normalized progress, durable lifecycle and revision identity; App handler commits under the parent owner lock)

**Run-control transitions** (transport `run_control` on `agent.command.bus`):

- `AdvanceRun`, `CompactRun` — state transitions handled only by the dedicated run_control consumer

**Owner-local processor messages** (no Messenger route):

- `RefreshRunContext` — attach passes rebuilt generated instructions directly to `RunMessageProcessor`; refreshes context without advancing execution

**Execution payloads** (`agent.execution.bus` → `llm` / `tool` / `agent` / `mcp` transports):

- `ExecuteLlmStepReference`, `ExecuteLlmStep`, `ExecuteCompactionStep` → `llm`. A provably lossless LLM input travels as an immutable `ExecuteLlmStepReference`: identity, `toolsRef`, digest version and digest, bound to the canonical start record's sequence and end offset before work is written (`CanonicalStartRecordBoundEffectInterface`). Other input keeps the full `ExecuteLlmStep`.
- `ExecuteToolCall`, `ExecuteShellToolCall` → `tool` by default (no YAML route; `ToolPayloadMiddleware` stamps it). Subagent and agent_resume calls go to `agent`; MCP-backed calls go to `mcp`.

`ExecuteToolCall`, `ExecuteShellToolCall`, `ToolCallResult` and `CompleteDeferredToolCall` are local typed processing values. `ToolPayloadMiddleware` seals their data before sending and transports only `ToolPayloadMessage`, a bounded identity and file reference. It resolves execution data after admission and result data after owner initialization under the run lock. Subagent and MCP routing run before sealing. Obsolete deferred completions may carry the original correlation reference plus deferred ID without reading its body. All deferred envelopes route to run_control regardless of prior execution stamps. The owner settles obsolete identity before hydration; an active correlation-only receipt is rejected rather than treated as a result. The compaction message format is unchanged. Critical tools own their external idempotency contracts; canonical events do not prove whether an external action occurred.

Producers/consumers and App-layer workers: `../../Application/AGENTS.md`.

## Contract boundaries

- Messages stay infrastructure-agnostic value objects
- Who dispatches/handles is Application / CodingAgent ownership, not TOON indexes

## Immutable child-launch input

`ExecuteToolCall` may carry an optional `ToolLaunchInputReferenceDTO` in `launchContext`:

- Only subagent calls carry a reference. Ordinary tools keep `null`.
- The reference contains producing run/turn/step/call/model, checksum, and byte length. It contains no path or conversation body.
- Owner publication seals the separate file before dispatch. HITL `withHumanInputAnswer()` preserves the reference.
- Messenger and SQL active tool batches serialize only the reference. `ToolLaunchContextDTO` is resolved input used locally by the execution worker.

## Maintenance

When a message type is added, removed, or re-routed, update this file and `../../Application/AGENTS.md` together.
