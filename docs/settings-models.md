---
builtin: true
description: Read when configuring AI providers, API keys, default and favorite models, reasoning levels, provider compatibility flags, or HTTP retry behavior.
---

# Model and Provider Settings

Model configuration lives under the top-level `ai:` section in Hatfield settings.
Secrets (API keys) belong in `~/.hatfield/settings.yaml` using `env:VAR` syntax, not plain text in project files when avoidable.
An `env:NAME` reference reads the environment variable verbatim; an unset or empty
variable means no key. Bare `env:` is a configuration error. Generic providers can
run without a key; Mistral requires one and rejects missing keys before a request.
Setup stores `env:NAME` when you enter an `env:` reference or an uppercase variable name. A literal key is stored as typed.

Known providers (`mistral`, `zai`, `deepseek`, `opencode-go`, `openai-codex`, `grok-cli`) ship as the bundled
`config/ai-catalog.yaml` (definitions present, `enabled: false`) and are copied to
`~/.hatfield/ai-catalog.yaml` on first run. That user catalog is the source of
provider/model defaults; enablement is manual (`setup` or sparse settings).
Settings `models:` overrides the catalog list wholesale. Full catalog behavior
(rebase, deltas-only sync, version skew, hand-adding models): [ai-catalog.md](ai-catalog.md).

Core settings overview: [settings.md](settings.md).

## Selection keys

| Key | Meaning |
|---|---|
| `ai.default_model` | Default `provider/model` reference |
| `ai.default_reasoning` | Default reasoning/thinking level when supported |
| `ai.favorite_models` | Ordered `provider/model` list cycled by Ctrl+P and managed with `/model-favourites` (saved to user settings) |

Every selectable model must be listed under its provider. Unknown model names are rejected even if a backend could load arbitrary models.

If `ai.default_model` names a model that is not available at startup, Hatfield uses the first available model and shows a warning. A value without a `/` is rejected. In the `/model` picker, Ctrl+F toggles a favorite.

## Provider entries (`ai.providers`)

Each provider key names a configured provider, such as `deepseek`, `openai-codex`, or `llama-local`. ChatGPT and Grok each use one saved OAuth account. Provider IDs do not select accounts.

For catalog providers, settings may stay sparse — scalars such as `enabled` / `api_key` /
`base_url` override the catalog; an explicit `models:` map replaces the catalog models
wholesale. Unknown provider ids (custom llama.cpp, RunPod, …) remain full definitions
in settings and pass through unchanged.

OpenCode Go uses `OPENCODE_API_KEY` by default. Run `hatfield providers:update`
and enable the provider with the Providers tab in `hatfield setup`. An explicit `api_key`
setting overrides the default, including `env:` references.

Muse uses the Responses endpoint; the other bundled models use chat completions.
OpenCode restricts Muse by region and permits training on Contributor prompts
and completions. `/usage` does not report Go subscription limits because the
console endpoint requires separate browser-session credentials.

### ChatGPT GPT-6.2 models

Run `hatfield providers:update` to refresh an existing user catalog, then select
`openai-codex/gpt-6.2-astra` (GPT-6.2 Astra) or
`openai-codex/gpt-6.2-sol` (GPT-6.2 Sol). This does not switch your default model.
Both support text/image input, function tools, and API reasoning efforts
`low`, `medium`, `high`, `xhigh`, and `max`. A requested UI level of `off` or
`minimal` omits the effort option; it does not disable reasoning or send
`none`/`minimal` to the API.

Hatfield pins both context windows to the curated **272,000-token** pricing tier.
The catalog records **128,000 tokens** of output metadata; this is not an enforced
request output limit. The upstream API model pages advertise a
raw 1.05M-token window and premium pricing above 272K; these are not Hatfield's
configured limits. Codex metadata also differs (Astra 272K, Sol 500K), so neither
upstream API nor Codex windows should replace the curated cap during updates.
See the official [Astra](https://developers.openai.com/api/docs/models/gpt-6.2-astra)
and [Sol](https://developers.openai.com/api/docs/models/gpt-6.2-sol) model pages,
and [Pi's Codex catalog](https://github.com/earendil-works/pi/blob/cead615b48b80d1c61eecab2f0b576d16eeaf4c5/packages/ai/catalog/providers/openai-codex.ts).

### Mistral and Vibe subscription keys

Mistral uses Symfony AI's native Mistral bridge at `https://api.mistral.ai`, including
Mistral-specific tool/message formatting and streamed thinking content. Run
`hatfield providers:update`, then the Providers tab in `hatfield setup` and select **Mistral**.
The default environment variable is `MISTRAL_API_KEY`; set it in the environment
that launches Hatfield. A manually obtained Vibe/subscription API key or a regular
Mistral API key can be supplied. Hatfield does not perform Mistral browser sign-in
or read Vibe's credential files.

Sparse settings are sufficient:

```yaml
ai:
  providers:
    mistral:
      enabled: true
      api_key: env:MISTRAL_API_KEY
```

Only these models are bundled (prices in USD per million tokens):

| Model reference | Input | Cached input | Output | Reasoning levels |
|---|---:|---:|---:|---|
| `mistral/zai-glm-5-3-flash` | 0.15 | 0.03 | 0.50 | low, high, max |
| `mistral/deepseek-v4-1-flash-1017` | 0.30 | 0.007 | 1.20 | off, low, high, xhigh, max |
| `mistral/zai-glm-5-3` | 1.40 | 0.14 | 4.40 | low, high, max |
| `mistral/mistral-large-4` | 0.70 | 0.07 | 2.10 | low, medium, high |

All four support tools; all except GLM 5.3 support image input. GLM 5.3/Flash
and Large 4 cannot disable reasoning; an inherited **off** setting leaves the
API's default reasoning enabled. Model access depends on the key and plan.
An explicit `api_key` setting overrides the catalog default.

Subscription usage consumes the plan's shared Studio/API/Vibe budget; it is not
unlimited. Regular API keys may incur ordinary API charges. Hatfield's token cost
display uses API-equivalent prices, not your subscription balance or bill.
Hatfield does not currently query Mistral subscription quota.

### Z.ai (GLM)

The `zai` provider ships `glm-5.3`, `glm-5.3-flash`, and `glm-5.4` against the
GLM Coding Plan endpoint (`https://api.z.ai/api/coding/paas/v4`). Sparse settings
stay sufficient:

```yaml
ai:
  providers:
    zai:
      enabled: true
      api_key: env:ZAI_API_KEY
```

**GLM 5.4** (multimodal input, 1M context, 128K output, thinking levels `low`/`high`/`max`) is in the GLM Coding Plan catalog entry. No pay-as-you-go rates are published, so the catalog omits `cost`: the cost is unknown, not free. The bundled `thinking_level_map` and `zai_tool_stream`/`supports_reasoning_effort`
compatibility mirror GLM 5.3/Flash.

GLM 5.3, 5.3 Flash and 5.4 always think: they accept only the `low`, `high` and
`max` thinking levels and cannot turn thinking off. Every request enables thinking
with `thinking: {type: enabled, clear_thinking: false}` and sends one of those
`reasoning_effort` values. Any other configured level is clamped to the nearest one
and `off` runs at `low`.

Common fields:

| Field | Meaning |
|---|---|
| `type` | Provider bridge type: `generic` (default, OpenAI-compatible chat completions), `mistral`, `opencode-go`, `chatgpt`, or `grok`. Unknown types fail when the provider is built. |
| `enabled` | Whether the provider is active |
| `base_url` | API base URL |
| `api` | Descriptive wire API label in catalog entries (for example `openai-completions`); the bridge is selected by `type`, not this field |
| `api_key` | Secret or `env:NAME` |
| `completions_path` | Completions path (default `/v1/chat/completions` for `generic`) |
| `embeddings_path` | Embeddings path when non-default (default `/v1/embeddings`) |
| `supports_completions` / `supports_embeddings` | Capability flags (defaults `true` / `false`) |
| `supports_thinking_levels` | Set `false` to disable reasoning-level cycling for the provider's models (default `true`) |
| `compatibility` | Thinking format and other request quirks; see the compatibility flags below |
| `models` | Map of model id → model metadata |

OAuth providers:

- `type: chatgpt` uses verified direct-token OAuth in `~/.hatfield/chatgpt-auth.json` via `hatfield auth:chatgpt login`. The bundled identifier remains `openai-codex` to preserve existing model references. Old Codex grants are not reused.
- `type: grok` (Grok CLI / cli-chat-proxy) stores tokens under key `grok-cli` via `hatfield auth:grok`. Do not set `api_key`.

ChatGPT uses HTTP/SSE only at `https://api.openai.com/v1/responses` and sends full history on every request. There are no `transport` or WebSocket-cache settings. Remove old `type: codex` overrides; they are unsupported. The configured YAML model list is not proof of account entitlement. `/usage` shows the plan-management URL, not a numeric ChatGPT quota.

Model metadata typically includes display `name`, `context_window`, `max_tokens`,
`input` modalities, `tool_calling`, `reasoning`, optional `thinking_level_map`, `cost`,
and optional per-model `compatibility` (for example `pin_context_window`).

A `compatibility` block, per provider or per model, accepts:

| Flag | Meaning |
|---|---|
| `supports_reasoning_effort` | Sends OpenAI-style `reasoning_effort` (default `true`); an explicit model value overrides the provider value |
| `thinking_format` | Non-OpenAI thinking wire format: `mistral`, `zai` (`thinking.type` plus `clear_thinking`), `deepseek` (`thinking.type`), `chatgpt` (`reasoning.effort`) or `llama_cpp` |
| `zai_tool_stream` | Model streams z.ai tool calls |
| `requires_reasoning_content_on_assistant_messages` | Assistant messages without thinking still carry an empty `reasoning_content` field (DeepSeek) |
| `pin_context_window` | `providers:update` keeps the catalog `context_window` instead of the models.dev value |
| `forced_thinking` | Model always thinks: the level picker offers no `off`, a configured `off` runs at the lowest supported level, and `thinking: disabled` is never sent. A model whose map declares no explicit level keeps `off` as its only level and sends no thinking option |

## Reasoning / thinking levels

When a model advertises reasoning support, Hatfield maps user-facing levels
(`off`, `minimal`, `low`, `medium`, `high`, `xhigh`, `max`) through the model’s
`thinking_level_map` and provider compatibility rules. A level the map does not
cover is clamped to the nearest supported level, the next one up first (for example
`medium` → `high` and `xhigh` → `max` on a `low`/`high`/`max` model). A level the
map covers but maps to `null` sends no reasoning option, so the provider default
applies. `off` is the exception for z.ai and DeepSeek thinking formats, which
explicitly disable thinking. For `mistral` models, `off` sends the mapped value as
`reasoning_effort` (for example `none`) when the map has one; a `null` mapping sends nothing. Models flagged `forced_thinking` never disable
thinking: the level picker offers only the levels that request an effort, and a
configured `off` runs at the lowest one.

`ai.default_reasoning` supplies the session default; TUI `/model` flows may persist sparse overrides.

ChatGPT sends the selected reasoning level as request-level `reasoning.effort` on every request, including resumed sessions and subagents. Changing the effort can reduce prompt-cache reuse.

`gpt-6.1-sol` supports `low`, `medium`, `high`, `xhigh`, and `max` reasoning
efforts. Selecting `off` or `minimal` sends no effort value; neither disables
reasoning.

## HTTP reliability policy

Outbound LLM timeouts and the **application** retry budget are internal policy,
not settings. ChatGPT generation uses 300 seconds idle and no total deadline;
other providers use the shared policy below. OAuth operations and explicit
operation-specific budgets remain separate. Known permanent ChatGPT
subscription-limit errors are terminal and are not retried.

These values are not configurable in settings.

| Policy | Value | Meaning |
|---|---|---|
| `timeout` | `30` | Idle timeout per HTTP request (seconds) |
| `max_duration` | `0` | Total request duration budget (seconds); `0` = no total limit |
| `max_retries` | `5` | Retries after the initial attempt (six attempts total) |
| `base_delay_ms` | `1000` | Exponential backoff base delay |
| `max_delay_ms` | `60000` | Cap for a single backoff delay |

`timeout` is the SSE/body idle timeout while waiting for the next chunk after headers. A silent HTTP 200 stream therefore fails over through `LlmRequestRetryExecutor` at `timeout`. User cancel during that wait aborts the in-flight request through the HTTP progress hook instead of waiting for the timer.

Total duration is fixed at `0` (off) for ordinary generation so that long
responses are not cut off while still producing reasoning or output.
Idle timeouts still detect stalled connections. The former `ai.http` overrides
are unsupported and should be removed from settings.

`LlmRequestRetryExecutor` owns the single bounded budget, including HTTP status errors, idle timeouts, failed stream chunks, and thinking-only recoveries. Outbound LLM HTTP clients apply only `timeout` / `max_duration`; they are not wrapped in Symfony `RetryableHttpClient`. Retry progress is emitted as transient `llm.request_retrying` (seq=`0`) for the TUI working status. User cancellation stops further attempts and backoff. Failed partial streams are discarded before the next attempt; tool side effects are not replayed.

After the application budget is exhausted, failures are terminal (`retryable: false`) and emit `llm_step_failed` then `agent_end(reason=failed)`. Messenger `llm` transport retries are not a second hidden LLM retry budget for these classified provider errors.

## Model reference format

Use `providerKey/modelId` (illustrative example: `deepseek/deepseek-v4-pro`). The provider key is the map key under `ai.providers`, not necessarily a public vendor slug.

## Minimal example

Illustrative only — provider/model names and context sizes below are **examples**, not built-in defaults. Copy and adapt to your real providers.

```yaml
ai:
  default_model: llama-local/qwen3-coder
  default_reasoning: medium
  providers:
    # Custom ids are full definitions. A bundled id such as `deepseek` would
    # replace that provider's catalog models instead.
    llama-local:
      type: generic
      enabled: true
      base_url: http://127.0.0.1:8080
      supports_completions: true
      models:
        qwen3-coder:
          name: Qwen3 Coder
          context_window: 262144
          input: [text]
          tool_calling: true
          reasoning: true
```

## Related

- Compaction model overrides: [compaction.md](compaction.md)
- Session identity / provider cache key: [session-storage.md](session-storage.md)
