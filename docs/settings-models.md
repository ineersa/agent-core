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

An unavailable `--model` or an invalid `--reasoning` stops startup, including when `--prompt` is given. Without an explicit model, Hatfield uses the saved session model if available, then `ai.default_model`, then the first available model.

If `ai.default_model` names a model that is not available, Hatfield starts with the first available model and lists the stale default under **Default model** in the loaded-resources block (Ctrl+R). An ACP client is told in a `warning` notice at the first prompt of a new session that uses the replacement. A value without a `/` stops startup with `Configured ai.default_model "…" is invalid. Expected format: provider/model.` In the `/model` picker, Ctrl+F toggles a favorite.

Choosing a model or reasoning level in the TUI changes the default for future sessions. `/model`, Ctrl+P and Shift+Tab save `ai.default_model` or `ai.default_reasoning` to user settings. The `--model` and `--reasoning` flags do not, with or without `--resume`: they apply to that session only. To change the default on purpose, edit `ai.default_model` in user settings or use `hatfield setup`.

The footer shows the selected model while idle. During a request, `selected:` means the runtime has not yet confirmed the model. If you switch while a response is streaming, `◆ provider/a → provider/b` means **a** is answering and **b** is selected. After the response, `last: provider/a → provider/b` keeps that distinction until the new selection is confirmed. Between requests during active work, `last:` identifies the previous response even when the selection matches. `/usage` lists the selection separately from the answering or last response model. Each model's color shows its reasoning level. The arrow also appears if only the reasoning level differs.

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
`/usage` does not report Go subscription limits because the console endpoint
requires separate browser-session credentials.

### Enable a bundled provider

Every bundled provider ships disabled. Enable it in the Providers tab of
`hatfield setup`, or with a sparse overlay in user settings:

```yaml
ai:
  providers:
    deepseek:
      enabled: true
      api_key: env:DEEPSEEK_API_KEY
```

Export the variable in the environment that starts Hatfield. Enabled providers'
models appear in `/model`.

| Provider id | Credential | Notes |
|---|---|---|
| `mistral` | `env:MISTRAL_API_KEY` (catalog default) | see [Mistral](#mistral-and-vibe-subscription-keys) |
| `zai` | add `api_key: env:ZAI_API_KEY`; the catalog has none | GLM Coding Plan endpoint |
| `deepseek` | add `api_key: env:DEEPSEEK_API_KEY`; the catalog has none | any variable name works |
| `opencode-go` | `env:OPENCODE_API_KEY` (catalog default) | an explicit `api_key` overrides it |
| `openai-codex` | none; run `hatfield auth:chatgpt login --consent` | see [OAuth providers](#oauth-providers) |
| `grok-cli` | none; run `hatfield auth:grok` | see [OAuth providers](#oauth-providers); do not set `api_key` |

### ChatGPT GPT-6.3 Astra

Run `hatfield providers:update` after upgrading, then select
`openai-codex/gpt-6.3-astra` (GPT-6.3 Astra). This does not switch your default
model. It supports text/image input, function tools, and reasoning efforts
`low`, `medium`, `high`, `xhigh`, and `max`. Thinking cannot be disabled:
requested UI levels `off` and `minimal` both resolve to `low`, rather than
sending unsupported `none` or `minimal` efforts to the API.

Hatfield pins its context window to the curated **272,000-token** pricing tier.
The catalog records **128,000 tokens** of output metadata; this is not an enforced
request output limit. An explicit provider `models:` map in settings replaces
the catalog list, so include the new model there if you maintain such a map.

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
request output limit. Do not replace the curated cap with upstream API or Codex
window sizes during updates.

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

The bundled Mistral models are:

| Model reference | Reasoning levels |
|---|---|
| `mistral/zai-glm-5-3-flash` | low, high, max |
| `mistral/deepseek-v4-1-flash-1017` | off, low, high, xhigh, max |
| `mistral/zai-glm-5-3` | low, high, max |
| `mistral/mistral-large-4` | low, medium, high |

All four support tools; all except GLM 5.3 support image input. GLM 5.3/Flash
and Large 4 cannot disable reasoning; an inherited **off** setting leaves the
API's default reasoning enabled. Model access depends on the key and plan.
An explicit `api_key` setting overrides the catalog default.

Subscription usage shares the plan's budget and is not unlimited. Hatfield does
not currently query Mistral subscription quota.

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

**GLM 5.4** (multimodal input, 1M context, 128K output, thinking levels `low`/`high`/`max`) is in the GLM Coding Plan catalog entry. No pay-as-you-go rates are published, so the catalog omits `cost`: the cost is unknown, not free.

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

### OAuth providers

- `type: chatgpt` (bundled id `openai-codex`) keeps one verified account in `~/.hatfield/chatgpt-auth.json`. Enable the provider in `hatfield setup`, then sign in with `hatfield auth:chatgpt login --consent`. Without `--consent`, the sign-in is saved but ChatGPT plan usage stays disabled, and requests fail with `ChatGPT plan usage is disabled. Run auth:chatgpt login --consent to enable it.` `--no-browser` prints the URL instead of opening a browser. `--manual` asks you to paste the complete callback URL instead of waiting on a local listener. `hatfield auth:chatgpt refresh` renews credentials, and `hatfield auth:chatgpt disconnect` removes them. The bundled identifier remains `openai-codex` to preserve existing model references. Old Codex grants are not reused.
- `type: grok` (bundled id `grok-cli`) uses one saved xAI account, stored in `~/.hatfield/auth.json`. Enable the provider in `hatfield setup`, then run `hatfield auth:grok`. `--no-browser` prints the URL instead of opening a browser, `--timeout` (default 300 seconds) bounds the callback wait, `--port` (default 56122) sets the callback port, and `--refresh` renews existing credentials. Do not set `api_key`.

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

`ai.default_reasoning` supplies the default level. Shift+Tab saves the level you choose as that default. A model change that lowers the current level to one the new model supports also saves the lower level (see [Selection keys](#selection-keys)).

ChatGPT sends the selected reasoning level as request-level `reasoning.effort` on every request, including resumed sessions and subagents. Changing the effort can reduce prompt-cache reuse.

`gpt-6.1-sol` supports `low`, `medium`, `high`, `xhigh`, and `max` reasoning
efforts. Selecting `off` or `minimal` sends no effort value; neither disables
reasoning.

## HTTP reliability policy

Timeouts and retries are not settings. Each LLM request has an idle timeout of 30
seconds (300 seconds for ChatGPT generation), and there is no total request deadline.
A failed request is retried up to 5 times with exponential backoff starting at 1
second and capped at 60 seconds. Cancelling the run stops further attempts. A
ChatGPT subscription-limit error is not retried. A failure that remains after the
retries is reported as a failed step.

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

### Add an OpenAI-compatible endpoint

Use a new provider id. A bundled id such as `deepseek` would replace that provider's catalog model list instead. The model names and sizes below are illustrative.

```yaml
ai:
  default_model: myproxy/gpt-4.1   # optional; see Selection keys
  providers:
    myproxy:
      type: generic                 # default; OpenAI-compatible chat completions
      enabled: true
      base_url: https://llm.example.com
      api_key: env:MYPROXY_API_KEY  # unset or empty means no key
      completions_path: /v1/chat/completions   # default
      models:
        gpt-4.1:
          name: GPT-4.1
          context_window: 1047576
          input: [text]
          tool_calling: true
          reasoning: false
```

Requests go to `base_url` followed by `completions_path`, here `https://llm.example.com/v1/chat/completions`. Only models listed under `models:` can be selected. Check the result with `/model`, or with `/settings-show ai.providers.myproxy`.

## Related

- Compaction model overrides: [compaction.md](compaction.md)
- Session identity / provider cache key: [session-storage.md](session-storage.md)
