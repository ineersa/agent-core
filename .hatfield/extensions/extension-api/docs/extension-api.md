---
builtin: true
description: Read when installing or enabling an extension package, following its lifecycle, configuring its settings or skills, or starting a minimal extension skeleton.
---

# Hatfield Extension API Authoring Overview

Package `ineersa/hatfield-extension-api` (`Ineersa\Hatfield\ExtensionApi\`) is the stable surface
extensions compile against. Host Hatfield injects a concrete `ExtensionApiInterface` at startup.

## Boundary

Extensions **may** depend on this package and Symfony TUI public widgets (for TUI extensions).
Extensions **must not** depend on CodingAgent internals, AgentCore, in-repo `Ineersa\Tui\*`,
Symfony DI/AI, settings loaders, tool registry internals, or packaging code. Host code implements
and consumes these contracts but must not depend on concrete extension implementations.
Host adapters intentionally map public DTOs and handlers into internal models; this small cost
keeps the separately published API stable and is not an internal boundary workaround.

## Enablement

1. Install the extension package into a Composer root: `<project>/.hatfield/extensions` (project scope) or `~/.hatfield/extensions` (user scope). Use `hatfield setup` (Extensions tab) for packages in Hatfield's catalog, or run `composer require <vendor/package>` inside that root. Hatfield loads `<root>/vendor/autoload.php` for both roots, project first. The package `composer.json` needs a PSR-4 `autoload` entry for its classes; bundled packages also set `"type": "hatfield-extension"` and `"extra": {"hatfield": {"extension": "<FQCN of the HatfieldExtensionInterface class>"}}`, which setup uses to identify the entry class.
2. Enable the class by adding its FQCN under `extensions.enabled` in `<project>/.hatfield/settings.yaml` or `~/.hatfield/settings.yaml`. Project settings may also list classes under `extensions.project_extensions`, which are appended to the resolved list; user settings reject that key (see docs/settings.md).
3. Restart Hatfield. `HatfieldExtensionInterface::register(ExtensionApiInterface $api)`
   runs on console command startup in each process, including consumers. `/new`
   inside a running host does not reload classes. Session-start hooks are a
   separate interactive-controller lifecycle, not worker-start callbacks.
   Failures in construction, logger injection, registration or subscriber attachment
   are caught and logged; other extensions continue loading. Partial registrations
   are **not rolled back**, so a failed load can leave earlier registrations active.

```php
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;

final class ExampleExtension implements HatfieldExtensionInterface
{
    public function register(ExtensionApiInterface $api): void
    {
        // register tools, hooks, commands, skills, …
    }
}
```

## Core host capabilities

| API | Purpose |
|---|---|
| `registerTool` | Permanent tools |
| `registerToolCallHook` / `registerToolResultHook` | Pre/post tool hooks |
| `registerToolCallRewriteHook` | Rewrite arguments for a named tool or `*` (all tools) |
| `registerCommand` | Slash commands |
| `registerPromptContributor` | System prompt injection |
| `registerSkill` | Package-local skill directory (`SKILL.md`) |
| `getSettings` / `getCwd` | Extension settings bag + project CWD |
| `exec` | Safe argv exec (no shell interpolation) |
| `registerAfterTurnCommitHook` | Stable post-turn commits |
| `registerSessionStartHook` | Interactive controller session start |
| `registerSessionDeletedHook` | Permanent local deletion completed (captured target identity) |
| `registerBeforeCompactionHook` | Compaction contribution/trim |
| `sessionEvents` | Read canonical session events |
| `session` + `Session\Event` subscribers | Selected interactive session, its live events, and `sendMessage` automatic messages |
| `isChildRun` | Host-owned session/native-child identity: child vs main run; unknown identity throws |
| `isTemporarySession` | Host-owned temporary-session identity of the run's root session; unknown identity throws |
| `agent` / extension-agent jobs | Isolated agent calls + async jobs |
| `tools` | Standalone noninteractive invocation of registered tools |
| `notifyOwner` | Attributed notification through the owner mailbox |
| `registerRecurringJobSource` | Extension-owned recurring jobs on Symfony Scheduler |

Tool handlers can return `Tool\DTO\ToolResponseDTO(content, structuredContent, isError)`.
`content` is what the model reads. `structuredContent` is any JSON value (a map, a
list, or a scalar) for scripts and extensions; it is not sent to the model when
`content` has text. Without text, the model receives the value as JSON. Do not put a
serialized copy of the value in `content`. `null` means absent; `[]` is a present
empty value. Existing handler return forms remain supported. Registered calls expose
the same value on `ToolInvocationResultDTO::structuredContent`, independently of
`content` and `text`. `ToolRegistrationDTO::outputSchema` optionally declares the
value's JSON Schema; declare one when a tool can return a structured `null`, so
code-mode scripts receive `null` instead of text.


Focused references: [extension-api-tools.md](extension-api-tools.md),
[extension-api-runtime.md](extension-api-runtime.md),
[extension-api-tui.md](extension-api-tui.md).

## Settings and CWD

`getSettings('task_workflow')` returns `extensions.settings.task_workflow` (array, possibly empty).
Paths should resolve against `getCwd()`, not the extension install path, unless you intentionally use `__DIR__` for package assets.

Use `Ineersa\Hatfield\ExtensionApi\Path\PathResolver::resolve($path, $cwd)`
to interpret paths the same way as Hatfield's file tools. Pass the session CWD
explicitly; omitting it uses the process CWD. The resolver expands `~` and
`~/`, normalizes separators and `.`/`..` segments, and rejects null bytes,
relative CWDs, and `~user` syntax with `InvalidArgumentException`. Resolution
is lexical: it neither checks existence nor follows symlinks, so its output
alone does not establish filesystem containment.

For editable setup fields, implement `ConfigurableExtensionInterface::getConfiguration()`
with Symfony Config's `ConfigurationInterface`. Its tree root names the
`extensions.settings` key; use native node defaults, validation and `info()`.
Set node attribute `hatfield.model_picker` to `true` for a generation-model picker.
Configuration inspection does not call `register()`.

The Extensions tab in `hatfield setup` lists built-ins and matching packages from Hatfield's
own Composer `suggest` catalog, not every installed extension. For catalog packages,
Composer `extra.hatfield.extension` identifies the entry class; it does not add an
arbitrary package to setup. Configure other custom extensions manually through
`extensions.enabled` (or the project-only `extensions.project_extensions`) and `extensions.settings.<tree-root>` in settings YAML.

## Skills

`registerSkill($skillDirectory)` registers a skill directory scanned after CLI and
project/user auto-discovery paths (and only when skill auto-discovery is enabled).
The host stores the string as given and does **not** currently validate absolute vs
relative paths — pass an absolute package path such as `__DIR__.'/skills/foo'` so
resolution does not depend on process CWD.

## Versioning

Treat this package as a published API. Additive methods may appear; do not rely on host-private classes.

### Live session metadata and events

`session()->getSessionEventsPath(): ?string` returns the absolute path to the selected session's canonical `events.jsonl`, using the configured sessions directory. It returns `null` when no session is selected; the accessor does not open, create, or modify the file.

`session()->getContextUsage(): ?SessionContextUsageDTO` reads the selected interactive session's model and context usage from the same live projection as the footer and `/usage`. The data-only DTO lives in `Ineersa\Hatfield\ExtensionApi\Session\DTO` and contains `model: ?string` (the footer model name), `contextTokens: ?int` (latest-turn input tokens, not cumulative billing tokens), and `contextWindow: ?int`. Unknown fields are `null`; no measurement is fabricated before usage arrives. It returns `null` when no matching interactive session state is selected, including outside the interactive process. Reads do not poll providers or read transcripts.

The following `Ineersa\Hatfield\ExtensionApi\Session\Event` additions are observed in the interactive process:

| Event | Additional data |
| --- | --- |
| `InputRequestedEvent` | For approvals, `toolName` (`?string`) and `arguments` (`?array`, keyed by argument name). For questions, `question` (`?string`) and `options` (`?array`, an ordered list of `['label' => string, 'description' => string]`, including Yes/No for boolean confirmations). Fields are `null` when not applicable or not supplied. This includes observed child requests when details are available; `childRunId` still identifies the child. |
| `TurnFailedEvent` | `errorMessage` (`?string`), the canonical user-facing `AgentEnd.error` when supplied, passed through without further rewriting. It may already be redacted, control-normalized and length-capped upstream; it is not necessarily raw provider text. A failed turn does not mean the interactive session closed. |
| `SessionClosingEvent` | `reason` (`?string`) is `'graceful'` for a normal quit or `'failure'` for a fatal interactive/controller failure. `lastError` (`?string`) carries the original fatal error when supplied. Reload and session switch are not closes. Signal shutdown or abrupt process exit may send no event; detect those outside the app. |
| `UserPromptSubmittedEvent` | `sessionId` and `text` (both `string`). Emitted for locally submitted interactive chat prompts, including the prompt given on the command line at startup (a launcher’s initial prompt is indistinguishable from the user’s), and not for automatic messages, schedules, mail, replay, shell/slash commands or approval/question answers. Published after local validation and canonical selection, before transport dispatch or queuing. It reports submission, not that the model consumed the prompt. |

Existing constructors still work; the newly added constructor parameters default to `null`. Extensions subscribing to prompt or input events should treat prompt text and arguments as potentially sensitive and avoid logging or exposing them by default.

### Permanent session deletion

Register `AfterSessionDeletedHookInterface` with `registerSessionDeletedHook()`. The host calls `onAfterSessionDeleted()` only after the local metadata transaction and filesystem removal succeed. Its data-only `DTO\AfterSessionDeletedHookContextDTO` carries the normalized `runId`, stored `cwd`, and nullable `parentRunId`, captured before deletion. Do not look up deleted identity or substitute the attached session. Ordinary shutdown, switching sessions, missing sessions and failed deletion do not call this hook. Hook exceptions are logged and isolated; they cannot undo local deletion or prevent subsequent hooks. Callbacks run synchronously; bound external requests and do not dispatch into the deleted session's queue. There is no durable retry or eventual-delivery guarantee.
