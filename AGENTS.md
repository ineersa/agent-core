# Agent Core

## Documentation index

- Usage and configuration: [docs index](docs/README.md), [settings](docs/settings.md), [model/provider settings](docs/settings-models.md).
- Agent workflows: [agents](docs/agents.md), [skills](docs/skills.md), [tools](docs/tools.md), [background work and schedules](docs/background-processes.md).
- Editor and ACP clients: [ACP agent](docs/acp.md).
- Extension authoring: [public Extension API](.hatfield/extensions/extension-api/docs/extension-api.md).
- Implementation: [architecture index](architecture/README.md), [processes and cooperative consumers](architecture/processes-and-queues.md), [scheduling](architecture/scheduling.md), [ACP agent](architecture/acp.md).
- Validation and releases: [TUI testing](docs/tui-testing.md), [distribution](docs/distribution.md), [changelog](CHANGELOG.md), [logging setup](docs/datadog.md).
- `hatfield_docs` exposes curated operational guides, not architecture internals. Use `list`, then `read` by ID; do not assume every Markdown file is bundled.

## Project rules

- Read the nearest nested `AGENTS.md` before editing an area. Local rules cannot weaken root rules.
- Implement finalized requirements only. Ask about unresolved product behavior or public APIs.
- Use the smallest solution. Keep configuration in YAML except `config/bundles.php`. Prefer invokable Symfony commands.
- Delete dead code and unsupported fallback paths. Add compatibility only when requested or required by a published API.
- Do not add HTTP controllers, routes, web sessions, or web-serving FrameworkBundle features.
- Use Hatfield settings for themes. When adding core settings, update `.hatfield/settings.yaml` and `docs/settings.md` together. Document bundled extensions' user-facing tools, commands and settings in `docs/extensions.md`, which `hatfield_docs` serves; keep package internals in the package README.
- Use snake_case for model-facing tool arguments in core and bundled extensions; preserve external schemas.
- Keep `session_id === run_id`. Use canonical session `events.jsonl`; do not add `metadata.yaml`.

## Development rules

- Do not delete comments that explain non-obvious logic, invariants, concurrency, lifecycle, or rationale unless that logic is removed; update them when code changes. Drop only noise that restates the obvious.
- **Never run `git reset --hard`, rewrite history, reset the working tree, or force-push without explicit user approval.** Inspect first with `git status`, `git log --oneline --decorate -5`, and `git diff`. Prefer `git revert`, `git restore <file>`, or `git merge --abort`. If you cannot name exactly what would be lost, do not proceed.
- Do not add backward-compatibility code during active development unless the user asks or the code belongs to a published API such as `ExtensionApi` with a documented deprecation window. Replace old behavior and update its tests and docs.
- Semantic type suffixes: `EventTypeEnum`, `UserEventService`, `RuntimeEventMapper`, `SettingsProvider`, `TranscriptProjector`, `Repository`, `Factory`, `DTO`, etc.
- Use existing project and framework facilities instead of custom or lower-level replacements unless the user explicitly approves an exception. This includes Symfony components, Doctrine ORM, Serializer, Validator, EventDispatcher, Messenger, Lock, and the project TUI abstractions.
- Keep PRs focused and reviewable; agree on smaller slices before implementation grows into a large cross-cutting change. Exclude unrelated changes.
- **At most two code-review cycles per task/change.** Main follows the `code-review` skill: review alongside one background auditor, then verify all findings directly. A second cycle is optional. Retries count; fixes and new commits do not reset the limit. If cycle two still finds actionable issues or remains unresolved, stop and escalate to the user before further fixes or delivery. Never launch a third cycle.
- Keep CodingAgent policy out of AgentCore. Extend generic building blocks and reuse existing orchestration instead of adding parallel coordinators or mirroring native execution state.
- Keep DTOs data-only in `DTO` namespaces, without interfaces or constructor validation. Put validators in `Validator`/`Validation`, exceptions in `Exception` with an `Exception` suffix, and import types instead of embedding fully qualified names.
- Use Symfony Serializer and Validator at input boundaries; return typed validation errors or refusals instead of generic exceptions or magic strings. Simplify complex predicates rather than multiplying state-combination tests around them.
- Generate one metadata-based Doctrine migration for an unmerged feature's final schema; never hand-write migrations. Put architecture explanations in `architecture/`, Hatfield usage guidance in `docs/`, and omit task/checkpoint labels from shipped documentation.
- No production APIs or paths solely for tests. No `ReflectionClass::newInstanceWithoutConstructor()`, `Closure::bind()`, or constructor bypass in production. Test helpers stay in tests.
- Every caught exception must be rethrown/propagated or explicitly logged as intentional local degradation. Empty catch blocks are forbidden.
- Never hide or replace the actual error. The original exception or provider message must reach the user, the model, and the logs; curated or generic text may be added beside it or used when no message exists, never substituted for it.
- A failed file operation keeps PHP's reason: use Symfony `Filesystem`, or call `error_clear_last()` right before the silenced native call and report `error_get_last()`; a file that exists but cannot be read is not a missing file.
- Runtime logs: structured event-style messages with correlation fields (`run_id`, `session_id`, `component`, `event_type`); do not log raw prompts, tool output, env values, API keys, or full session content by default. See `docs/datadog.md`.

## Architecture

- Treat `depfile.yaml` and `castor deptrac` as authoritative. Do not invent stricter blanket dependency bans.
- Keep AgentCore independent of CodingAgent, TUI, and extensions.
- Keep CodingAgent independent of TUI except Deptrac-approved bootstrap code. Never depend on concrete extensions; TUI may use owning CodingAgent services within Deptrac rules.
- Do not invent Runtime Contract wrappers merely to hide an allowed CodingAgent dependency.
- Keep ExtensionApi independent of host internals and concrete extensions. Concrete extensions use public contracts and explicitly approved vendor APIs only.

## Validation

- Run all QA, tests, lint, analysis, formatting, and docs validation through Castor in the exact checkout.
- Use raw `vendor/bin/*` only to isolate a Castor failure.
- **Never overwrite, truncate, delete, or replace real user or project settings for tests, diagnostics, or fixture setup.** This applies to main, subagents, and their subprocesses. In particular, never write test defaults to the user's `~/.hatfield/settings.yaml`.
- Use the existing Castor/test-harness HOME and directory isolation helpers. Do not recreate their setup with ad hoc shell commands or redirect fixtures through inherited `$HOME`. Before writing a fixture, verify that its resolved destination is inside the disposable test directory and cannot resolve through a symlink to real configuration.
- A shell prefix such as `HOME=<temporary-directory> command` affects only that command; it does not change `$HOME` for subsequent commands after `&&` or `;`. Never rely on it to isolate later file writes. Main must enforce these settings-safety rules in delegated test work.
- Rewrite timing-dependent or flaky tests to use deterministic synchronization, or delete them. Never repair them with sleeps, timing-based polling, retries, or increased timeouts. Missing coverage is preferable to flaky coverage; record the coverage lost when deleting a test.
- Before test work or runtime, TUI, Messenger, or database validation, load `.agents/skills/testing/SKILL.md` and read `tests/AGENTS.md`.
- Apply that prerequisite to every agent. Test-related child handoffs must confirm both reads.
- Never signal root-owned workers or processes tagged with `HATFIELD_SESSION_ID`.
- **Never issue `tmux kill-session` or `tmux kill-server` from agent commands, delegated agents, or ad hoc cleanup scripts, even when a diagnostic suggests doing so.** Never derive destructive cleanup targets from pane lookups, command substitution, or session-name patterns. A missing or stale target can destroy the user's session and the running agent. Existing automated Castor/test-harness teardown remains permitted under its built-in ownership checks; this is not permission to invoke its destructive commands manually.
- Exit test TUIs through their own application controls in the exact pane recorded at launch, after verifying that the pane still belongs to the test. If ownership or target identity is uncertain, leave the pane alone and report the uncertainty. Main must enforce these restrictions in every delegated tmux task.
