---
builtin: true
description: Read when configuring agent definition discovery and paths, prompt template paths, skill search paths, or extension loading for agents.
---

# Agent and Prompt Settings

Behavioral details for agents and prompts live in dedicated docs. This page lists the
settings keys and discovery rules only.

- Agent runtime behavior → [agents.md](agents.md)
- Reviewer/auditor/verifier setup and model defaults → [code-review.md](code-review.md)
- Prompt templates → [prompt-templates.md](prompt-templates.md)
- System prompt and AGENTS.md project instructions → [system-prompt.md](system-prompt.md)
- Core settings → [settings.md](settings.md)
- Approvals / SafeGuard → [approvals.md](approvals.md)

## Agents (`agents:`)

| Key | Meaning | Default |
|---|---|---|
| `agents.enabled` | Master switch for agent discovery | `true` |
| `agents.paths` | Extra definition files/dirs (highest precedence) | `[]` |
| `agents.subagent_tool_timeout_seconds` | Deferred-batch deadline for foreground subagent tool | `86400` (min `60`) |
| `agents.subagent_excluded_tools` | Tool names always removed from child runs | `hatfield_docs` |
| `agents.extensions.always_on` | Extension classes always loaded for children | includes SafeGuard |

### Discovery order (low → high)

1. `~/.agents/*.md`
2. `<cwd>/.agents/*.md`
3. `~/.hatfield/agents/*.md`
4. `<cwd>/.hatfield/agents/*.md`
5. `agents.paths` entries (file or directory)

Directories are scanned **non-recursively** for `*.md`. Later layers override earlier definitions by name.
Bundled starter agents install via `hatfield agents:init` into `~/.hatfield/agents/`.

Child extensions: effective allowlist = `agents.extensions.always_on` ∪ optional frontmatter `extensions` on the agent definition. Omitted frontmatter extensions means **no** optional child extensions (does not inherit global `extensions.enabled`).

## Prompts (`prompts:`)

Top-level `prompts:` is a list of additional template files or directories (see [prompt-templates.md](prompt-templates.md)).

Auto-discovery (before settings paths):

1. `~/.hatfield/prompts/*.md`
2. `<cwd>/.hatfield/prompts/*.md`

Repeatable CLI `--prompt-template` paths are scanned last. The first duplicate
name wins, so these do not override an auto-discovered name. Use
`--no-prompt-templates` with explicit CLI paths to suppress the earlier sources.

## Skills

Skills have no `skills:` settings key. Control them with the `--no-skills`, `--skills-path` and `--skills` flags, and with the directories extensions register. `--no-skills` does not stop the built-in skills from being copied to `~/.hatfield/skills/`. Search order, precedence and the frontmatter rules are in [skills.md](skills.md).

## Extensions (`extensions:`)

| Key | Meaning |
|---|---|
| `extensions.enabled` | List of fully-qualified extension classes to load for the parent session |
| `extensions.project_extensions` | Project settings only: classes appended to the resolved `extensions.enabled` list (see [settings.md](settings.md)) |
| `extensions.settings.<key>` | Opaque settings bag returned by `ExtensionApiInterface::getSettings()` |

Extensions load from project `.hatfield/extensions/vendor/autoload.php`, then user
`~/.hatfield/extensions/vendor/autoload.php`, when present; project packages win collisions.
Registrations are process-local and load on console command startup, including
workers. Restart Hatfield after changing extension code or enablement; `/new`
inside an already running host does not reload PHP classes.

Keep `.hatfield/extensions/composer.json` with `config.prepend-autoloader: false`.
Otherwise the extensions autoloader can shadow host packages such as `symfony/tui`.

Built-in SafeGuard and Scheduling need no Composer package; use
the Extensions tab in `hatfield setup` to select enablement. SafeGuard is in child always-on
defaults; Scheduling is optional and disabled by default.
Project packages (task-workflow, observational-memory) document setup and settings
in **package-local README files** shipped with each extension repository/package.
For task workflow, read the installed `ineersa/hatfield-ext-task-workflow` package's
`README.md`. Extension-specific settings are **not** core `hatfield_docs` catalog entries.

## MCP

MCP is configured in JSON files, not the main settings YAML — see [mcp.md](mcp.md).
