# Documentation

## Use and configure Hatfield

| Task | Guide |
|---|---|
| Find the steps for a common request | [Common tasks](common-tasks.md) |
| Install or upgrade | [Installation](installation.md) |
| Use the terminal, paste attachments, navigate or cancel | [Terminal usage](terminal-usage.md) |
| Drive Hatfield from an editor or another ACP client | [ACP agent](acp.md) |
| Look up command-line flags and subcommands | [Command-line reference](cli.md) |
| Change settings or discover effective configuration | [Settings](settings.md) |
| Change the terminal theme or write a theme file | [Themes](themes.md) |
| Connect providers and select models | [Model settings](settings-models.md), [provider catalog](ai-catalog.md) |
| Change the system prompt or project instructions (AGENTS.md) | [System prompt and project context](system-prompt.md) |
| Define agents, tools, skills or prompts | [Agent settings](settings-agents.md), [agents](agents.md), [skills](skills.md), [prompt templates](prompt-templates.md) |
| Install, enable, configure or troubleshoot extensions | [Extensions](extensions.md) |
| Review a committed change | [Code review](code-review.md) |
| Choose tools or enable PHP orchestration | [Tools and code mode](tools.md) |
| Run background or recurring work | [Background work and schedules](background-processes.md) |
| Connect MCP servers | [MCP](mcp.md) |
| Handle approvals and questions | [Approvals](approvals.md), [human input](human-input.md) |
| Resume, select history or repair | [Sessions](session-storage.md) |
| Reduce model context | [Compaction](compaction.md) |
| Build an extension | [Public Extension API](../.hatfield/extensions/extension-api/docs/extension-api.md) |

The model's `hatfield_docs` tool exposes selected operational guides and the public
Extension API. Use `list` to discover IDs and `read` with an ID to load one; an ID is the
file name without `.md`. It does
not browse arbitrary files or automatically include optional-package READMEs.
Catalog selection uses `builtin: true` frontmatter; architecture and developer
references are intentionally not selected.

## Develop and operate the implementation

- [Architecture index](../architecture/README.md): ownership, queues, cooperative
  execution, state, code mode, scheduling and diagrams.
- [TUI testing](tui-testing.md), [Provider HTTP cassettes](llm-replay.md),
  [test coverage](test-coverage.md), [temporary test artifacts](test-artifacts.md).
- [Distribution](distribution.md), [PHAR](phar-packaging.md),
  [native packaging](static-packaging.md), [static build tools](../tools/static/README.md).
- [Local Datadog setup](datadog.md); [logging architecture](../architecture/logging.md).

Repository validation uses Castor. `castor docs:validate` checks the selected
catalog, package-safe links and maintained-document size limits; it is not a
Mermaid renderer or a factual-accuracy check.

Hatfield kernels do not generate Symfony's `config/reference.php` or
`config/schema.json` editor aids. Existing git-ignored copies are stale leftovers
and may be deleted manually; Hatfield does not remove them. No Castor task or CI
step reads them. An explicit `lint:yaml` command can still consult a leftover
`schema.json`, so remove that file before relying on lint after configuration
changes. Without it, basic YAML lint and component schemas remain available,
but generated package-schema validation does not.
