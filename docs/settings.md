---
builtin: true
description: Read when changing Hatfield settings, checking which settings file or layer wins, or configuring core runtime, TUI, logging, compaction, or environment settings.
---

# Hatfield Settings

Hatfield configuration is sparse YAML: built-in defaults apply until you override keys
in home or project settings. Hatfield does not copy `config/hatfield.defaults.yaml` into your home directory. Two bundled sets are copied on use: the AI catalog to `~/.hatfield/ai-catalog.yaml` on first run, and built-in skills into `~/.hatfield/skills/`.

## Interactive setup

Run `hatfield setup` for Settings, Providers, Extensions, Skills, and Agents. It defaults to user
settings; `hatfield setup --project` opens in project scope. `hatfield setup` needs an interactive terminal; without one, edit the YAML files directly. Press **F2** to switch
scope, **Tab** or **Shift+Tab** to switch tabs, and **Esc** to go back or exit.
In Settings, confirming a valid edit saves it to the selected scope immediately.
**● Set here** means the selected scope has an override; **○ Not set here**
means it does not. The markers describe where the setting is written, not
which value takes precedence. When the footer shows **d**, press it to choose
an override to remove from that scope.
Defaults are shown in field help; editors distinguish the effective source from
the value in the scope being edited. Extension selections and favorite models use
multiselects: **Space** toggles, **Enter** confirms, **Esc** cancels. Open-ended
collections such as extra prompt paths still accept one-line YAML, for example
`[~/team/prompts]`.
Catalog-provider and Extension actions save when confirmed. Custom providers use
**Connection**, **Models**, and **Advanced compatibility** sections with an explicit
**Save changes** or **Save and enable** action. **Apply model to draft** stages a model
without saving the provider. Enable/disable changes preserve other provider overrides.
Esc cancels an open editor or unsaved provider draft. Package installations still require confirmation. Saving rewrites YAML and
does not preserve comments or formatting. Settings are read when Hatfield starts: run `/reload` or restart Hatfield to apply saved changes. A new session in the same process keeps the settings it started with.

## Precedence

Later sources win via structured overlay (`AppConfigLoader`):

1. AI catalog (`~/.hatfield/ai-catalog.yaml`, bootstrapped from bundled `config/ai-catalog.yaml`; providers ship disabled until enabled via settings or `setup`)
2. Built-in defaults shipped with the install (`config/hatfield.defaults.yaml`)
3. `~/.hatfield/settings.yaml`
4. `<project>/.hatfield/settings.yaml`

Merge rules:

- **Associative maps** deep-merge (higher layer overrides matching keys; untouched lower keys survive).
- **Provider `models:` maps** replace wholesale (pin/trim); they do not deep-merge individual model ids.
- **Lists** (sequential arrays) are replaced entirely by the higher layer — no append/index-merge.
- **Scalars** (and `null`) in a higher layer replace the lower value.

Known providers in user/project settings are **sparse overlays** (for example
`{ enabled: true, api_key: env:ZAI_API_KEY }`). Full model lists and connection
defaults come from the AI catalog. Catalog bootstrap does **not** auto-enable
providers. See [ai-catalog.md](ai-catalog.md) for the precedence diagram,
`hatfield providers:update`, manual `setup`, and version-skew warning.

Use only keys you intend to change. Full snapshots of defaults are unnecessary.

Related focused references:

- AI catalog → [ai-catalog.md](ai-catalog.md)
- Models and providers → [settings-models.md](settings-models.md)
- Agents, prompts, skills, extensions → [settings-agents.md](settings-agents.md)
- Skills behavior (`/skill:`, on-demand-only) → [skills.md](skills.md)
- Sessions → [session-storage.md](session-storage.md)
- Compaction → [compaction.md](compaction.md)
- Approvals / SafeGuard → [approvals.md](approvals.md)
- Background processes → [background-processes.md](background-processes.md)

## Directory layout

| Path | Role |
|---|---|
| `~/.hatfield/ai-catalog.yaml` | User AI catalog (see [ai-catalog.md](ai-catalog.md)) |
| `~/.hatfield/settings.yaml` | User overrides |
| `~/.hatfield/chatgpt-auth.json` | Single-account verified ChatGPT grant; use `auth:chatgpt login` |
| `~/.hatfield/auth.json` | Grok credentials and retained legacy records; not used for ChatGPT |
| `<cwd>/.hatfield/settings.yaml` | Project overrides |
| `<cwd>/.hatfield/sessions/` | Session storage (ignored by git) |
| `<cwd>/.hatfield/tmp/` | Tool/output-cap/bg temp data |
| `<cwd>/.hatfield/logs/` | Application logs (default `logging.path`) |
| `~/.hatfield/extensions/`, `<cwd>/.hatfield/extensions/` | User-wide and project Composer extension installations |
| `~/.hatfield/skills/` | User skills, including materialized built-in skills (see [skills.md](skills.md)) |
| `~/.hatfield/agents/`, `<cwd>/.hatfield/agents/` | Agent definitions |
| `~/.hatfield/prompts/`, `<cwd>/.hatfield/prompts/` | Prompt templates |
| `~/.hatfield/mcp.json`, `<cwd>/.hatfield/mcp.json` | MCP servers |
| `~/.hatfield/SYSTEM.md`, `<cwd>/.hatfield/SYSTEM.md`, `APPEND_SYSTEM.md` in the same places | System prompt replacement and additions (see [system prompt](system-prompt.md)) |
| `~/.agents/`, `<cwd>/.agents/` | Also searched for skills, agent definitions and `AGENTS.md` (see [system prompt](system-prompt.md)) |

## Path resolution

Relative paths in settings resolve against the **active project CWD** (not the install/PHAR path).
`~` expands to the user home. Absolute paths are used as-is.

## Core keys

### TUI

| Key | Meaning | Default (built-in) |
|---|---|---|
| `tui.theme` | Theme id. Bundled ids, file format and lookup: [themes](themes.md) | `cyberpunk` |
| `tui.theme_paths` | Theme YAML search paths, in precedence order (list replace) | bundled `config/themes`, `.hatfield/themes`, `~/.hatfield/themes` |
| `tui.transcript.compact_groups` | Start with consecutive tool calls and thinking grouped in the TUI; `false` starts in the ordinary transcript | `true` |
| `tui.transcript.thinking.visible` | Show thinking blocks | `true` |
| `tui.transcript.thinking.style` | Thinking presentation: `dim_italic`, `dim` or `italic`; other values leave the base style unchanged | `dim_italic` |
| `tui.transcript.previews.expanded_by_default` | Expand previews | `false` |
| `tui.transcript.previews.tool_result_lines` | Tool result preview lines | `8` |
| `tui.transcript.previews.diff_lines` | Diff preview lines | `20` |

A new installation starts in compact activity. Use **Ctrl+G** to switch between compact activity and the ordinary transcript for the current session; set `tui.transcript.compact_groups` to `false` to start every session in the ordinary transcript. While it runs, a compact group shows up to three running calls and a count of any others, a `Thinking…` line while a thought streams, and its by-kind summary, which stays when the group is done. A call that is still receiving its arguments is marked `(preparing…)`. A call whose output was capped carries `(capped)` on its own line when the group holds only that call; otherwise its kind is counted first in the summary (`read ×1 (1 capped)`). Either way the notice is not printed in the compact transcript; the ordinary transcript still shows it. **Ctrl+O** still controls tool output and diff previews independently.

Theme colour tokens that are missing or empty render with the default terminal foreground. A colour or var that Symfony TUI cannot parse (a non-string value, malformed hex, or unknown name such as an undefined var) is dropped when the theme loads and logs a `tui.theme.invalid_color` warning naming the file and key; that token then renders unstyled.

### Sessions and logging

| Key | Meaning | Default |
|---|---|---|
| `sessions.path` | Base directory for sessions (relative → CWD) | `.hatfield/sessions` |
| `logging.path` | Log directory (relative → CWD) | `.hatfield/logs` |
| `logging.level` | Minimum PSR-3 level: `debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency` | `warning` |
| `logging.max_files` | Daily rotated log files to retain | `2` |

### Compaction (summary)

| Key | Meaning | Default |
|---|---|---|
| `compaction.auto_enabled` | Automatic compaction (manual `/compact` is always available) | `true` |
| `compaction.compact_after_tokens` | Absolute token threshold | `250000` |
| `compaction.keep_recent_tokens` | Retained tail | `20000` |
| `compaction.model` / `thinking_level` | Compaction model selection; `null` uses the session's | `null` |
| `compaction.provider_overrides` / `model_overrides` | Maps keyed by provider id (`provider_overrides`) or `provider/model` (`model_overrides`). Each entry accepts `compact_after_tokens`, `model` and `thinking_level`; model entries win over provider entries. | empty |

Full compaction behavior: [compaction.md](compaction.md).

### Context-budget reminders

| Key | Meaning |
|---|---|
| `context_budget_reminders.early_input_tokens` | Early wrap-up advisory threshold. Default `200000`. |
| `context_budget_reminders.urgent_remaining_tokens` | Urgent remaining-token reserve. Default `25000`. |
| `context_budget_reminders.disable_for_main` | Suppress early and urgent reminders in parent sessions. Default `true`. |
| `context_budget_reminders.disable_for_subagents` | Suppress early and urgent reminders in named subagents. Default `false`. |

Parent reminders are off by default. Subagent reminders remain on by default. Each flag affects only its run kind. Reminder flags and thresholds do not control automatic compaction or context-limit enforcement.

### Tool execution

There is **no** global tool timeout. Each blocking tool sets its own deadline, such
as `tools.bash.default_timeout_seconds`, or the `timeout_seconds` argument of a
`code_mode` call.

### Output cap

| Key | Meaning | Default |
|---|---|---|
| `tools.output_cap.default_cap` | Non-doc char cap | `20000` |
| `tools.output_cap.doc_cap` | Char cap for doc-like paths (`.md`, `.txt`, `.toon`) | `50000` |

Artifacts use `.hatfield/tmp/output-cap` under the active project CWD. Orphan
cleanup uses an internal 24-hour retention; lifecycle cleanup runs earlier.

### Images

| Key | Default |
|---|---|
| `tools.image.max_bytes` | `10485760` |
| `tools.image.max_width` | `4096` |
| `tools.image.max_height` | `2000` |

Resize and encoding limits are internal. The keys above set the input limits.

### Bash / background

| Key | Default |
|---|---|
| `tools.bash.default_timeout_seconds` | `30` |
| `tools.bash.max_timeout_seconds` | `null` (uncapped; set a positive integer for an operator cap) |
| `tools.bash.log_tail_chars` | `20000` (maximum log characters returned as command output) |
| `tools.background_process.log_tail_chars` | `5000` |

Background logs use `.hatfield/tmp/bg` under the active project CWD.

### Removed settings

These keys are no longer read: `tools.execution.*`, `runtime.llm_concurrency`,
`ai.http.*`, the former image encoding, Bash polling, artifact and background
stop-grace keys, `forks`, `context_budget_reminders.disable_for_forks`, provider
`api`, `compatibility.supports_developer_role`, and
`extensions.settings.observational_memory.{storage,model,observer,reflector,pools}`.
Remove them from your overrides; Hatfield does not rewrite settings files. The `fork`
tool no longer exists, so remove it from `--tools` and `--tools-excluded` too.

Model `max_tokens` is descriptive catalog metadata, not an enforced output limit.

### code_mode

| Key | Meaning | Default |
|---|---|---|
| `tools.code_mode.enabled` | Make the `code_mode` tool visible and callable, and move the other tools into scripts | `false` |

`code_mode` runs arbitrary PHP in an owned subprocess. Keep it disabled until you
want that capability. Direct PHP filesystem and process calls inside the script
bypass toolbox hooks and approvals. Any launcher sandbox, such as `hatfield-safe`
with bubblewrap, is inherited rather than created by the tool. Each call accepts optional `timeout_seconds` (default 1800, no tool-specific maximum) and `memory_limit_mb` (default 256 MiB, maximum 1024). These are per-call tool arguments, not settings. Nested handlers remain cooperative
while blocked. Checkout and PHAR reuse the launching PHP CLI. Fused/static binaries
still need `php` on `PATH`; without one, code mode stays off and the startup summary
says so. When enabled, the model sees only the direct tools and reaches the others
from scripts. See [tools.md](tools.md#tool-surface).

See [background-processes.md](background-processes.md).

### Observational memory retrieval

OM requires `extensions.settings.observational_memory.librarian.url`, the full absolute
HTTP(S) MCP endpoint without credentials, query or fragment. `timeout_seconds`
defaults to 30 and is bounded to 1–300. Optional `token` accepts a bearer token or
`env:NAME` reference and is shared by MCP retrieval and the content-free HTTP OM API;
omit it for anonymous local servers. No second URL is configured.

Librarian owns observation, reflection, storage and journal-backed evidence. Hatfield
sends only terminal boundary identifiers asynchronously and reads current-session
projections for compaction and `/om-view`. Unavailable or empty projections continue
ordinary compaction. `memory_search` and ID-only `recall` stay project-scoped MCP tools.
Linked Git worktrees and child runs are excluded from OM; worktrees are never
redirected to the primary checkout. Other unknown keys in that block remain errors,
and a valid `librarian.url` is still required.

Install/configure the package with the Extensions tab in `hatfield setup` for user-wide
settings, or under project `extensions`. Keep OM in `extensions.enabled` when
replacing that list. See the package README at `.hatfield/extensions/observational-memory/README.md` for
configuration. Existing SQLite files are neither opened nor deleted by the thin client.

## When a setting seems ignored

- Check the effective value and where it comes from: `/settings-show <group-or-path>`, for example `/settings-show ai`.
- A project `.hatfield/settings.yaml` overrides the same key from user settings.
- Lists (`extensions.enabled`, `prompts`, `agents.paths`, `tui.theme_paths`) and a provider's `models:` map replace the lower layer instead of merging. To add extensions to the inherited list, use `extensions.project_extensions` in project settings.
- Settings are read at startup. Run `/reload` or restart Hatfield after editing a file.
- A misspelled key usually has no effect and no error, so check the spelling against this guide. The exception is `agents.*`: an unknown key there is rejected.
- The model is chosen in this order: `--model`, the model saved with a resumed session, `ai.default_model`, then the first available model. Each step applies only when its model is available. See [model settings](settings-models.md#selection-keys).

## Environment variables

| Variable | Role |
|---|---|
| `HATFIELD_CAPTURE_ERRORS` | `1` (default) surface caught errors in TUI; `0` crash for tests |
| `HATFIELD_AGENTS_DISABLED` | `1` or `true` blocks every subagent launch in the process. The launch fails with `Agent subagent launches are globally disabled (HATFIELD_AGENTS_DISABLED=1).` |
| `HATFIELD_CWD` | Set by Hatfield at startup, from `--cwd` or the current directory; do not set it yourself. Use `hatfield agent --cwd=<dir>` to choose a project |
| `HATFIELD_CACHE_DIR` | Override cache directory |
| `HATFIELD_LOG_DIR` | Override log directory |
| `HATFIELD_BINARY_PATH` | Subprocess/runtime executable override (tests, custom installs) |
| `HATFIELD_LLM_RAW_STREAM_CAPTURE` | Any value except empty, `0` or `false` enables raw provider stream capture to `var/tmp/llm-raw-stream-capture-<timestamp>-<id>.jsonl` under the working directory. Captures contain raw model stream data; keep them private. |
| `HATFIELD_WRITE_PROMPT_CACHE_DIAGNOSTICS` | `0` (default) skips append-only structural prompt-cache diagnostics; launch future runs with `HATFIELD_WRITE_PROMPT_CACHE_DIAGNOSTICS=1` to enable privacy-safe `diagnostics/prompt-cache.jsonl` records for `session:cache:inspect` |
| `HATFIELD_LLM_RAW_STREAM_CAPTURE_PATH` | Capture path |
| `HATFIELD_APPROVAL_CHANNEL` | Non-empty capability signal that an approval channel exists (see [approvals.md](approvals.md)) |

Provider API keys are not `HATFIELD_*` variables. Reference your own variable name with `api_key: env:NAME` (see [model settings](settings-models.md)).

## `.hatfield/` policy

`extensions.auto_update` defaults to `true`: an interactive session checks and
installs available extension updates automatically before loading extensions.
Turn it off in **Settings → Preferences → Extensions** in `hatfield setup`, or
set `extensions.auto_update: false` in user or project settings. This skips the
update check, but startup still waits for any active Hatfield automatic install.
See [extension updates](installation.md#extension-updates-at-interactive-startup) for details.

Open the Extensions tab in `hatfield setup` to install and configure extensions.
`extensions.enabled` replaces the inherited list when set. In project
`.hatfield/settings.yaml`, use `extensions.project_extensions` to add classes to
the resolved list without copying it. This also works when the project explicitly
replaces `extensions.enabled`. Classes are deduplicated in first-seen order.
User settings reject `extensions.project_extensions`. In project setup,
**Add to project** changes only the additions list; base enablement indicates
whether it is inherited or replaced. Removing an addition does not turn off an
extension enabled in the base list. Named-agent selection stays separate.
Use **F2** to switch between user and project scope. Installation alone does
not enable an extension: use Configure and Save. Extension packages provide
their own Symfony Config definitions.

For an installed Composer extension, select **Uninstall** independently of
**Configure**. Confirm the package name and scope: setup removes its direct Composer
requirement, enablement entries, and extension settings block from that scope.
It leaves the other scope and stored extension data alone. Setup refuses removal
if the package lacks a trusted catalog identity, the scope is ambiguous, or existing settings cannot be safely read. If no `settings.yaml` exists,
uninstall leaves it absent. Uninstall does not load extension code. Disable built-in
extensions through Configure instead. Restart Hatfield after uninstalling.

Turning **Enabled for parent** off also turns that extension's agent selection off in the form. Re-enabling the parent does not restore that selection automatically. Save to persist the choices; existing sessions need a restart to load them.

New extension packages use a direct Composer requirement of `*`, allowing published
releases without Composer's inferred patch-level restriction. Dependency and PHP
requirements still apply. Before an interactive session loads extensions, Hatfield
checks for updates and automatically installs the resolved versions when an
installed extension's version or source revision changes. Dependency-only and
constraint-only refreshes do not trigger an install. Composer scripts and plugins
are disabled for automatic updates.

When an extension update is available, Hatfield can replace any matching direct
`^0.0.<patch>` extension requirement with `*`, including a range written by the
user. Exact pins, development requirements and unrelated library constraints are
preserved. Check failures warn and keep the installed versions; lock timeouts and
installation failures stop startup. Set `extensions.auto_update: false` or launch
with `--no-interaction` to skip automatic updates. Restart Hatfield to check again;
`/new` inside a running host does not reload PHP extension code.

- Settings and extension enablement are project/user config.
- Sessions, tmp, cache, logs are runtime and should stay untracked.
- Extensions load from the project `.hatfield/extensions` and user `~/.hatfield/extensions` Composer autoloaders when enabled; project packages win collisions. Task workflow and observational memory document setup and settings in their package-local READMEs. For task workflow, read the installed `ineersa/hatfield-ext-task-workflow` package's `README.md`.

### Optional scheduling extension

The optional Scheduling extension is disabled by default. Open the Extensions tab in `hatfield setup`, select **Scheduling (built in)**, enable it for the parent, save, and start a new session. No Composer installation or scheduling settings are required. Disable it through the same form. Alternatively, add `Ineersa\CodingAgent\Extension\Builtin\Scheduling\SchedulingExtension` to `extensions.enabled` before starting a new session.

While disabled, neither the main-only `schedule` tool nor the `/schedule` command is available; no scheduling sources or dispatch callbacks are registered. Agents must use the current tool catalog to check availability. If `schedule` is absent, explain this prerequisite rather than assuming availability or changing settings without user approval. See [recurring work](background-processes.md#recurring-work-schedule) for usage. Definitions belong to the current live controller and are not restored when Hatfield reopens.

### Hatfield 360 session reporting

In `hatfield setup`, open **Extensions**, select **Hatfield 360 (built in)**,
enable it for the parent in the desired scope, and save. Alternatively, add
`Ineersa\HatfieldExt\Hatfield360\Hatfield360Extension` to your existing
`extensions.enabled` list. No Composer installation is needed.
Start Hatfield through an explicit Hatfield 360 agent launch; the launcher
supplies the Unix socket path and scoped credentials. Do not set them in YAML
or copy them into a shell profile. Wrappers must preserve the launch-supplied
environment and access to the socket.

The extension reports conversation selection, foreground work and correlated
approval or question waits of the interactive session. Linux managed shells can also
attempt registration using the running Hatfield process identity. Outside a
managed launch it does nothing. Windows transport is not supported.

Hatfield 360 can show a completion notice after Hatfield confirms that the
response has been complete for at least five seconds with no active subagents
or pending input. The notice includes the end of the final response. Background scripts are shown
separately. Delivery is best effort: a disconnected app does not block editing,
and missed events are not replayed.
