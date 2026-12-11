# Request-time history conversion

[Architecture](README.md) · [Context construction](context-and-projection.md)

Canonical `events.jsonl` never changes when switching providers/models.
`ImageGatingConvertHook` resolves image support for the exact qualified target model,
then `AgentMessageConverter::toMessageBagForTarget()` adapts current context at the
provider boundary.

| Target relationship | Conversion |
|---|---|
| Exact same qualified model | Keep call IDs unchanged, structured thinking and text/thinking signatures. ChatGPT streams composite `call_id\|item_id` IDs; keeping them lets the ChatGPT bridge restore the native function-call item ID |
| Different model/provider | Preserve message order, arguments and call/result associations; remap call IDs to bounded, sanitized, collision-safe names; drop `details.thinking` and ordered `thinking` parts (another model's reasoning is never replayed as text), plus thinking signatures and `text_signature` (native message identity); an assistant message left without text or tool calls is omitted from the request |
| Text-only model | Before conversion, `ImageGatingConvertHook` replaces each `image_ref` part with a `[Tool result image: ...]` text placeholder |

Source model identity comes from request-local `source_model` metadata populated on
replay from `llm_step_completed.model`, not a second stored assistant-payload field.
Provider aliases do not choose conversion policy; exact `provider/model` identity
does. Unknown source identity takes the different-model path, so signatures are
treated as nonportable. Matching tool results inherit the assistant call's mapping.
Assistant metadata `preserve_native_item_ids` records the outcome of the conversion
(true for an exact same-model message, false for a converted one); only
`ConversationHistoryConversion` reads it.
Thinking is dropped rather than converted to text because a target model treats
readable reasoning in an assistant message as part of the visible reply.
Incomplete call/result batches are rejected earlier by
`AgentMessageToolCallSequenceValidator`, not repaired here.

## Worker-local bag

```mermaid
flowchart TD
    Call["toMessageBagForTarget(messages, target)"] --> Empty{Target empty?}
    Empty -->|Yes| Fresh["Fresh bag via toMessageBag()<br/>active bag untouched"]
    Empty -->|No| Rebuild{"No active bag, other target,<br/>changed prefix or changed<br/>image readability?"}
    Rebuild -->|Yes| Full["Rebuild: convert all messages"]
    Rebuild -->|No| Same{Same message count?}
    Same -->|Yes| Reuse[Return active bag]
    Same -->|No| Open{"Previous context ends in an<br/>open tool-result batch?"}
    Open -->|No| Append["Convert only the new suffix"]
    Open -->|Yes| Tail["Rebuild trailing tool batch plus suffix"]
    Full --> Budget{"Estimated payload within 16 MiB?"}
    Append --> Budget
    Tail --> Budget
    Budget -->|Yes| Keep[Retain and return bag]
    Budget -->|No| Release["Return bag, then drop retained state"]
```

Each worker keeps one active target-aware `MessageBag`. Model switches, compaction,
history edits or non-prefix contexts fail the prefix check and rebuild. Generic
`toMessageBag()` callers always get a fresh bag. Request shapers rebuild messages
rather than mutating the supplied bag.

Retention is bounded three ways:

- **Size.** A conservative payload estimate over source messages and the converted bag
  (not PHP heap accounting) above `RETAINED_PAYLOAD_LIMIT` (16 MiB), or an
  unboundable graph, still returns the full bag but keeps nothing.
- **Idle.** `ConversionCacheIdleSubscriber` calls `evictIdleCache()` on idle
  `WorkerRunningEvent`s; the bag is dropped 60 seconds after its last use.
- **Image readability.** The converter records whether each `image_ref` path is a
  readable file. Image attachments read bytes at serialization, so any change forces
  a rebuild.

The converter deliberately does not implement `ResetInterface`, so Messenger service
resets keep incremental reuse across `ExecuteLlmStep` messages. No shared DB cache or
alternate canonical history is introduced.

Sources: [AgentMessageConverter](../src/AgentCore/Infrastructure/SymfonyAi/AgentMessageConverter.php),
[ConversationHistoryConversion](../src/AgentCore/Infrastructure/SymfonyAi/ConversationHistoryConversion.php),
[ConversionCacheIdleSubscriber](../src/AgentCore/Infrastructure/SymfonyAi/ConversionCacheIdleSubscriber.php),
[AgentMessageToolCallSequenceValidator](../src/AgentCore/Infrastructure/SymfonyAi/AgentMessageToolCallSequenceValidator.php),
[ImageGatingConvertHook](../src/CodingAgent/Tool/ImageProcessing/ImageGatingConvertHook.php);
composite ID splitting lives in the ChatGPT platform package's `ModelClient`.
