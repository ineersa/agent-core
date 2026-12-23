---
builtin: true
description: Read when enabling a bundled AI provider, running `hatfield providers:update`, adding a model to the catalog, or interpreting catalog version or cost estimates.
---

# AI Catalog

Hatfield ships a curated AI provider catalog: connection settings plus a small
model list per known provider (`mistral`, `zai`, `deepseek`, `opencode-go`, `openai-codex`, `grok-cli`).
The bundled file is frozen in the install. Its `version` (currently 23) increases
when the bundled catalog changes. Known providers ship **with
definitions present and `enabled: false`**. Enabling a provider is a settings /
setup step, not an automatic first-run action. Runtime never downloads
models.dev; only `hatfield providers:update` does, and only for metadata on
models you already have.

GPT-6.3 Astra is included under `openai-codex` for text/image input and local
function tools. It uses the pinned 272k context tier and supports reasoning
efforts `low`, `medium`, `high`, `xhigh` and `max`. Thinking cannot be disabled:
`off` and `minimal` selections resolve to `low`. Run `hatfield providers:update`
after upgrading to add it to an existing user catalog. An explicit settings
`models:` map still replaces the catalog list.

## Precedence

The catalog is the lowest layer of the settings overlay:

```
catalog  <  hatfield.defaults.yaml  <  ~/.hatfield/settings.yaml  <  <project>/.hatfield/settings.yaml
```

`hatfield providers:update` refreshes the metadata of existing catalog model ids from models.dev (context window, token limits, modalities, reasoning, tool calling and cost). It never adds new model ids, which it prints as hints, and never changes `base_url`, `api`, paths, auth, compatibility flags or `thinking_level_map`.

Settings win over the catalog. An explicit provider `models:` map in settings
**replaces** the catalog list wholesale (not a deep merge). Prefer sparse
settings (`enabled`, `api_key`). Favorites (`ai.favorite_models`) only sort the picker and feed Ctrl+P cycling; they do not hide other models.

## Where each field comes from

| Concern | Source |
|---|---|
| Connection (`base_url`, `api`, paths, quirks, auth command) | Bundled catalog; changes only with Hatfield releases |
| Curated model presence + `thinking_level_map` + `compatibility` flags (`forced_thinking`, `pin_context_window`, …) | Bundled catalog (seed); user-added models survive rebase |
| Cost / context / max tokens / modalities / reasoning / tool_calling | models.dev via `hatfield providers:update` (existing ids only; a `pin_context_window` model keeps its catalog context_window) |
| Enable, API keys, `models:` trim/extend, favorites, default model | Settings overlay |

## `hatfield providers:update`

1. Ensures `~/.hatfield/ai-catalog.yaml` exists (bootstrap copy if missing). A
   [broken copy](#broken-user-catalog) is reported and left unchanged, and the
   command fails (exit 1).
2. **Rebase** onto the bundled default: shared providers take the default’s
   connection fields and model list; model ids that exist only in your copy are
   kept; providers that exist only in your copy are kept whole. Version becomes
   the bundled version. (Deleting a bundled model from your copy does not stick —
   rebase restores it.)
3. **Sync** fetches `https://models.dev/api.json` and refreshes allowlisted
   metadata on matching model ids. A model with `compatibility.pin_context_window: true`
   keeps its catalog `context_window` — models.dev reports the raw model window,
   while curated caps encode real cost policy (the bundled GPT-6.x and GPT-5.6
   models are pinned to the 272k cheap pricing tier). Partial upstream `cost` maps refresh
   only the fields they provide and keep existing `cache_read` / `cache_write`
   values when those fields are absent. Explicit numeric zeros still apply.
   Every other metadata key still syncs. Unknown
   upstream ids are listed as `available upstream (not added): …`. Providers without a models.dev mapping are skipped with a warning and keep their catalog metadata; currently `opencode-go` is skipped.
4. Atomic write (`0600`). Offline / HTTP / JSON failures soft-fail (exit 0) and
   leave the file untouched.

Never taken from models.dev: `base_url`, `api`, paths, auth, compatibility,
`thinking_level_map`, or any new model id. The compatibility flags, including
`forced_thinking` for models that cannot turn thinking off, are described in
[settings-models.md](settings-models.md).

## Version skew

If a newer Hatfield release ships a higher catalog `version` than your user
copy, the TUI startup loaded-resources header shows:

```text
⚠ AI Catalog: update available — run `hatfield providers:update`
```

Press Ctrl+R to expand the loaded-resources detail. Resolve by running the
command (rebases + syncs, then clears the skew).

## Broken user catalog

When `~/.hatfield/ai-catalog.yaml` exists but cannot be read, is empty, is not
valid YAML or has no `providers` mapping, Hatfield starts with the bundled catalog.
Models you added by hand are missing until the file is correct again. The reason,
with the parser's message, is logged as a warning and shown in the startup header:

```text
⚠ AI Catalog: using the bundled catalog — <home>/.hatfield/ai-catalog.yaml is broken: Malformed inline YAML string at line 4.
```

Hatfield never overwrites a broken file. Correct it, or delete it to start again
from the bundled catalog.

## Interactive enablement

Use the Providers tab in `hatfield setup` to enable providers and configure
credentials. This is **manual**. First
catalog bootstrap only copies the bundled file to `~/.hatfield/ai-catalog.yaml`;
it does not enable providers or invent API keys. Sparse settings overlays such as
`ai.providers.zai: { enabled: true, api_key: env:ZAI_API_KEY }` remain the
non-interactive alternative.

## Adding a model by hand

Catalog presence is curated. New upstream ids from `providers:update` are hints
only. To use one:

1. Append the model under the provider’s `models:` map in
   `~/.hatfield/ai-catalog.yaml`. Ids that exist only in your user copy survive
   `providers:update`.
2. Or put a full `models:` map in `~/.hatfield/settings.yaml` (or project settings).
   This replaces the catalog list for that provider, so include every model id you
   still want selectable, not only the new one.

Favorites (`ai.favorite_models`) only quick-pick; they do not invent models.

## Paths

| Path | Role |
|---|---|
| `config/ai-catalog.yaml` | Bundled default (inside binary / install) |
| `~/.hatfield/ai-catalog.yaml` | User catalog (bootstrap + update target) |
| `~/.hatfield/settings.yaml` | User settings overlay |
| `<project>/.hatfield/settings.yaml` | Project settings overlay |

Related: [settings.md](settings.md), [settings-models.md](settings-models.md).

## Cost estimates

Catalog `cost` values are standard short-context API rates in USD per 1M tokens.
For the bundled GPT-6.x and GPT-5.6 models, Hatfield pins `context_window` to 272000 so
estimates stay on that flat tier. ChatGPT subscription sessions still show API-priced
estimates, not billed subscription charges.

Long-context premiums above 272k are not modeled.
