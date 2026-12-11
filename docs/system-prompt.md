---
builtin: true
description: Read when changing Hatfield's system prompt (SYSTEM.md or APPEND_SYSTEM.md), adding or debugging project instructions from AGENTS.md, or checking which context the model receives.
---

# System prompt and project context

## What the model receives

A session starts with one system message: Hatfield's system prompt. When an [ACP](acp.md) client supplies its own system prompt, it follows after a blank line in the same message. Context follows as user-context messages, in this order:

1. Project instructions: one `<project_instructions path="...">` block per AGENTS.md file, inside `<project_context>`.
2. Skills: `<skills_instructions>` with `<available_skills>`.
3. Agent definitions: `<agents_instructions>` with `<available_agents>`.
4. MCP server context, the `hatfield` CLI's tool listing and the session scratch directory, when present.

Your first message comes last. This context is rebuilt when a session starts and when a session is resumed.

## Base prompt: SYSTEM.md

Hatfield uses the first of these files that exists. Files are never merged.

| Order | Location | Scope |
|---|---|---|
| 1 | `<cwd>/.hatfield/SYSTEM.md` | This project |
| 2 | `~/.hatfield/SYSTEM.md` | All projects |
| 3 | `config/SYSTEM.md` in the Hatfield application directory | Built-in default |

`<cwd>` is the `--cwd` value when you pass one, otherwise the directory you launch Hatfield from. There is no settings key for the prompt; these files are its only inputs.

## Replacing SYSTEM.md

A `SYSTEM.md` replaces the whole built-in template. Keep every placeholder listed below. A missing placeholder removes its content:

- Without `{appends_part}`, APPEND_SYSTEM.md files and extension prompt contributions are not added.
- Without `{registered_guidelines}`, tool guidelines are not added.
- Without `{background_coordination}`, background-work instructions are not added.
- Without `{hatfield_cli}`, `{mcp_servers}` or `{scratch_directory}`, a `cli` run with bash is not told how to reach its other tools and MCP servers, or where its scratch directory is.
- Without `{date}` or `{cwd}`, those lines are not added.

Text in braces that is not a placeholder listed below stays as written.

## Placeholders

| Placeholder | Replaced with |
|---|---|
| `{registered_guidelines}` | One `<tool name="...">` block per tool of the session that has guidelines |
| `{background_coordination}` | Background-work instructions; child-agent lifecycle text is added when `subagent` or `agent_resume` is available |
| `{available_tools_list}` | One prompt line per tool that has one. The built-in template does not use it |
| `{hatfield_cli}` | On the `cli` surface with bash: how to use the hatfield CLI, and the tools `hatfield tools` reaches in the run. Empty otherwise |
| `{mcp_servers}` | On the `cli` surface with bash: the MCP servers in the run's scope, from `mcp.json`. Empty otherwise |
| `{scratch_directory}` | The session's scratch directory |
| `{appends_part}` | APPEND_SYSTEM.md content and extension prompt contributions |
| `{date}` | Current date as `YYYY-MM-DD` |
| `{cwd}` | Working directory |

## Appending: APPEND_SYSTEM.md

Hatfield reads these files when they exist, joins the ones found with a blank line, and inserts the result where the template has `{appends_part}`. Extension prompt contributions come after them.

1. `~/.hatfield/APPEND_SYSTEM.md`
2. `<cwd>/.hatfield/APPEND_SYSTEM.md`

The appended text uses the same placeholders, except that `{appends_part}` is empty inside it.

## Recipe: customise the system prompt safely

1. Prefer an append. Put your rules in `~/.hatfield/APPEND_SYSTEM.md` for every project, or in `<project>/.hatfield/APPEND_SYSTEM.md` for one project:

   ```markdown
   Use `rg` instead of `grep` when searching this repository.
   ```

2. Replace the whole prompt only when an append cannot do the job. Copy `config/SYSTEM.md` from the Hatfield application directory (the repository root in a source checkout) to `~/.hatfield/SYSTEM.md` or `<project>/.hatfield/SYSTEM.md`, edit it, and keep every placeholder in the table above.
3. Apply the change and verify it (see [When changes apply](#when-changes-apply) and [Verify](#verify)).

## Project instructions: AGENTS.md

Hatfield looks for `AGENTS.md`, or `AGENTS.MD` where `AGENTS.md` is absent, in two places and sends each file it finds as a `<project_instructions>` block. Global files come first, then ancestor files from the nearest directory upward.

1. **Global:** one file, the first found of `~/.hatfield/AGENTS.md`, `~/.hatfield/AGENTS.MD`, `~/.agents/AGENTS.md` and `~/.agents/AGENTS.MD`. A bare `~/AGENTS.md` is not read in this step.
2. **Ancestors:** starting at `<cwd>` and walking up to the filesystem root, each directory contributes one file. Hatfield checks `.hatfield/`, then `.agents/`, then the directory itself, using the first match in that order. Inside each location `AGENTS.md` wins over `AGENTS.MD`. A bare `AGENTS.md` in a directory is used only when neither `.hatfield/` nor `.agents/` has one. When your home directory is an ancestor of `<cwd>`, its bare `~/AGENTS.md` is read in this step.

`CLAUDE.md` is never read. Move its content into `AGENTS.md` or `APPEND_SYSTEM.md`.

## Where project files are looked up

Project-level `SYSTEM.md`, `APPEND_SYSTEM.md`, skills, agent definitions and prompt templates come only from the working directory, not from parent directories. AGENTS.md is the exception: it is found by walking up.

## Child agents

Child agents never receive `SYSTEM.md`. A child's system prompt is the agent definition body, followed by Hatfield's child harness from `config/SUBAGENT_SYSTEM.md`. You cannot override that harness.

- With `systemPromptMode: append` in the agent file, the child also receives the APPEND_SYSTEM.md files and extension prompt contributions.
- A child receives AGENTS.md only when `inheritProjectContext` is `true`, the default.

See [agent definitions](agents.md) for the frontmatter fields.

## When changes apply

- `SYSTEM.md`, `APPEND_SYSTEM.md` and AGENTS.md are read again whenever a session starts or is resumed. A new session (`/new`, then your first message) picks up edits.
- Skills, agent definitions and prompt templates are discovered once per Hatfield process. After changing them, restart Hatfield or run `/reload`. `/reload` restarts the process and resumes the same session. It is refused while a run is active.

## Verify

- The startup loaded-resources block, when it is shown, has a **Context** section that lists the AGENTS.md files found. Press Ctrl+R to expand its source paths. It also has **Skills**, **Prompts** and **Agents** sections.
- Hatfield has no command that prints the rendered system prompt. To check a `SYSTEM.md` or `APPEND_SYSTEM.md` edit, start a new session and ask the model to quote a sentence you added.

## Related

- [Skills](skills.md)
- [Prompt templates](prompt-templates.md)
- [Agent definitions](agents.md)
- [Settings](settings.md)
