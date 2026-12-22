---
builtin: true
description: Read when writing a Hatfield extension package, starting from its composer.json and entry class, or checking the extension API overview, lifecycle, host capabilities, settings, skills and session accessors.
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

Hatfield core and bundled extensions use snake_case for model-facing tool
argument names, in `parametersJsonSchema` and handler input alike. Third-party
and external MCP schemas pass through unchanged: the host does not translate
argument casing. Map tool arguments to downstream protocol names in the owning
handler; do not rename public API DTO properties or external wire fields.
Return data as native values or the `structuredContent` of `ToolResponseDTO`, not
pre-encoded JSON or TOON text. The CLI prints structured results as JSON and
leaves genuine text unchanged; direct/ACP tools retain readable structured data.

## Minimal extension

A package needs a `composer.json` and an entry class. This example adds one tool.

```text
acme-hello/
├── composer.json
└── src/HelloExtension.php
```

`composer.json`:

```json
{
    "name": "acme/hatfield-ext-hello",
    "description": "Adds a greeting tool to Hatfield.",
    "type": "hatfield-extension",
    "license": "MIT",
    "require": {
        "php": ">=8.5",
        "ineersa/hatfield-extension-api": "*"
    },
    "extra": {
        "hatfield": {
            "extension": "Acme\\HelloExtension\\HelloExtension"
        }
    },
    "autoload": {
        "psr-4": {
            "Acme\\HelloExtension\\": "src/"
        }
    }
}
```

`type` and `extra.hatfield.extension` let setup and automatic updates identify the
package. Loading depends only on the enabled class and the Composer autoloader.
Composer must be able to find `ineersa/hatfield-extension-api`. Until it is on
Packagist, add a `vcs` repository for `https://github.com/ineersa/hatfield-extension-api`
to the package's `composer.json`, as that package's README describes.

`src/HelloExtension.php`:

```php
<?php

declare(strict_types=1);

namespace Acme\HelloExtension;

use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\Hatfield\ExtensionApi\HatfieldExtensionInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ExtensionToolHandlerInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ToolRegistrationDTO;

final class HelloExtension implements HatfieldExtensionInterface
{
    public function register(ExtensionApiInterface $api): void
    {
        $api->registerTool(new ToolRegistrationDTO(
            name: 'hello_greet',
            description: 'Return a greeting for a name.',
            parametersJsonSchema: [
                'type' => 'object',
                'properties' => ['name' => ['type' => 'string']],
                'required' => ['name'],
                'additionalProperties' => false,
            ],
            handler: new class implements ExtensionToolHandlerInterface {
                public function __invoke(array $arguments): mixed
                {
                    return 'Hello, '.$arguments['name'].'!';
                }
            },
        ));
    }
}
```

To install it, add a Composer repository for the package to the root's `composer.json`
(for example a `path` or `vcs` entry), then run `composer require acme/hatfield-ext-hello:*`
in that root: `~/.hatfield/extensions` for user scope or `<project>/.hatfield/extensions`
for project scope. Setup does not list packages outside Hatfield's catalog.

Enable the class in settings, then run `/reload` or restart Hatfield:

```yaml
extensions:
  enabled:
    - Ineersa\CodingAgent\Extension\Builtin\SafeGuard\SafeGuardExtension
    - Acme\HelloExtension\HelloExtension
```

Verify the load in the **Extensions** section of the startup summary. The `hello_greet`
tool then appears in the tool catalog. Keep SafeGuard in the list. Installation,
enablement and troubleshooting for users are in [extensions](https://github.com/ineersa/agent-core/blob/main/docs/extensions.md).

## Lifecycle

Hatfield loads extensions when a console command starts, in each process, including
consumer processes, except for `session:list`. `HatfieldExtensionInterface::register(ExtensionApiInterface $api)`
runs once per process. `/new` inside a running host does not reload classes; `/reload`
restarts the process. Session-start hooks are a separate interactive-controller
lifecycle, not worker-start callbacks.

Failures in construction, logger injection, registration or subscriber attachment
are caught and logged; other extensions continue loading. Partial registrations
are **not rolled back**, so a failed load can leave earlier registrations active.

## Core host capabilities

| API | Purpose |
|---|---|
| `registerTool` | Permanent tools |
| `registerToolCallHook` | Pre-execution tool hooks: allow, block, replace the result or ask for approval |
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
| `session` + `Session\Event` subscribers | Selected interactive session, its live events, and `sendMessage` automatic messages |
| `isChildRun` | Host-owned session/native-child identity: child vs main run; unknown identity throws |
| `isTemporarySession` | Host-owned temporary-session identity of the run's root session; unknown identity throws |
| `registerExtensionAgentJobHandler` / `dispatchExtensionAgentJob` | Async extension-agent jobs |
| `tools` | Standalone noninteractive invocation of registered tools |
| `notifyOwner` | Attributed notification through the owner mailbox |
| `registerRecurringJobSource` | Extension-owned recurring jobs on Symfony Scheduler |

Tool handlers can return `Tool\DTO\ToolResponseDTO`, with the model-facing `content`
blocks and an optional `structuredContent` value for scripts. The rules for both,
and for `outputSchema`, are in [extension-api-tools.md](extension-api-tools.md#tool-registration).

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
arbitrary package to setup. A custom package's settings are YAML only: configure it
through `extensions.enabled` (or the project-only `extensions.project_extensions`) and
`extensions.settings.<tree-root>`.

## Skills

`registerSkill($skillDirectory)` registers a skill directory scanned after CLI and
project/user auto-discovery paths (and only when skill auto-discovery is enabled).
The host stores the string as given and does **not** currently validate absolute vs
relative paths — pass an absolute package path such as `__DIR__.'/skills/foo'` so
resolution does not depend on process CWD.

## Versioning

Treat this package as a published API. Additive methods may appear; do not rely on host-private classes. Changes, removals included, are listed with each Hatfield release in the [changelog](https://github.com/ineersa/agent-core/blob/main/CHANGELOG.md) and ship with that release's tag.

## Session context

`session()->getSessionEventsPath(): ?string` returns the absolute path to the selected session's canonical `events.jsonl`, using the configured sessions directory. It returns `null` when no session is selected; the accessor does not open, create, or modify the file.

`session()->getContextUsage(): ?SessionContextUsageDTO` reads the selected interactive session's model, reasoning effort, and context usage. The data-only DTO lives in `Ineersa\Hatfield\ExtensionApi\Session\DTO` and contains `model: ?string` (the answering model’s short name during a live stream, otherwise the selection), `contextTokens: ?int` (latest-turn input tokens, not cumulative billing tokens), `contextWindow: ?int`, and optional `reasoning: ?string = null` (the answering call’s clamped reasoning effort during a live stream, otherwise the current selection clamped to levels the model supports). The window is `null` while a different model answers. Token counts describe the latest measured turn, not a live estimate. Unknown fields are `null`. It returns `null` when no matching interactive session state is selected, including outside the interactive process. Reads do not poll providers or read transcripts.

The fields of each `Ineersa\Hatfield\ExtensionApi\Session\Event` class, including approval and question details, are listed in [extension-api-runtime.md](extension-api-runtime.md#selected-session-and-live-events). Do not log event prompt text or tool arguments by default; treat them as sensitive.

## Permanent session deletion

Register `AfterSessionDeletedHookInterface` with `registerSessionDeletedHook()`. The host calls `onAfterSessionDeleted()` only after the local metadata transaction and filesystem removal succeed. Its data-only `DTO\AfterSessionDeletedHookContextDTO` carries the normalized `runId`, stored `cwd`, and nullable `parentRunId`, captured before deletion. Do not look up deleted identity or substitute the attached session. Ordinary shutdown, switching sessions, missing sessions and failed deletion do not call this hook. Hook exceptions are logged and isolated; they cannot undo local deletion or prevent subsequent hooks. Callbacks run synchronously; bound external requests and do not dispatch into the deleted session's queue. There is no durable retry or eventual-delivery guarantee.
