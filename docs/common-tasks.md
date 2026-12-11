---
builtin: true
description: Read when the user asks how to add an MCP server, schedule recurring work, resume a session, choose the tool surface, use Hatfield from an editor, customise the system prompt, add a skill, agent or prompt template, switch the default model, add a provider, install an extension or change the theme, and you need the steps and the guide to read next.
---

# Common tasks

Short recipes for frequent requests. Each recipe gives the steps, then links to the
guide that owns the details. Settings live in `~/.hatfield/settings.yaml` (all
projects) and `<project>/.hatfield/settings.yaml` (this project). Slash commands such as
`/reload` are typed by the user in the terminal; ask the user to run them.

## Add an MCP server

1. Add the server under `mcpServers` in `<project>/.hatfield/mcp.json` (this project) or `~/.hatfield/mcp.json` (all projects):

   ```json
   {
     "mcpServers": {
       "docs": { "command": "npx", "args": ["-y", "some-mcp-server"] }
     }
   }
   ```

2. Ask the user to run `/reload` (or restart Hatfield), then check the server in `/mcp`.

Details, HTTP servers and OAuth: [MCP](mcp.md).

## Schedule recurring work

1. Enable the Scheduling extension: in `hatfield setup`, Extensions tab, select **Scheduling (built in)** and enable it for the parent; or add `Ineersa\CodingAgent\Extension\Builtin\Scheduling\SchedulingExtension` to `extensions.enabled`.
2. Ask the user to run `/reload` or restart Hatfield.
3. Call the `schedule` tool with `action: create`, `tool: bash`, `arguments: {"command": "..."}` and `every: "5 minutes"`. Use `action: list`, and `action: cancel` with `id`, to manage schedules.

Details: [Background and recurring work](background-processes.md#recurring-work-schedule) and [Extensions](extensions.md#scheduling).

## Resume a session

- In the terminal, `/resume` opens the picker of saved sessions.
- From a shell, `hatfield --resume=<id>` opens one; add `--cwd <dir>` for another project.
- `hatfield session:list --json` lists session IDs.

Details: [Sessions and history](session-storage.md).

## Choose the tool surface

1. Set `tools.surface` in settings: `cli` (the default) or `direct`.
2. Ask the user to restart Hatfield.

On `cli` the model is offered bash and a few direct tools, and reaches the other tools,
MCP tools included, with `hatfield tools` and `hatfield mcp` in bash. On `direct` every
tool is offered with its schema. ACP sessions always run `direct`.

Details: [Tool surfaces](tools.md#tool-surfaces) and [Settings](settings.md#tool-surface).

## Use Hatfield from an ACP editor

1. Configure a provider and a default model first (`hatfield setup`, Providers tab).
2. Set the editor's agent command to `hatfield` with the argument `acp`, and run it from the project directory (or pass `--cwd=DIR`).

Details, including the Zed example: [ACP agent](acp.md).

## Customise the system prompt

- Replace the whole built-in prompt: write `<project>/.hatfield/SYSTEM.md` or `~/.hatfield/SYSTEM.md`, keeping its placeholders.
- Add text to the built-in prompt: write `~/.hatfield/APPEND_SYSTEM.md` or `<project>/.hatfield/APPEND_SYSTEM.md`.
- Project instructions come from `AGENTS.md` files, not from these prompt files.

Details: [System prompt and project context](system-prompt.md).

## Add a skill

Create `<project>/.hatfield/skills/<name>/SKILL.md` for this project, or `~/.hatfield/skills/<name>/SKILL.md` for all projects. Give it a `description` in the frontmatter: a skill with an empty description stays out of the model's catalog.

Details: [Skills](skills.md).

## Add an agent

Create `<project>/.hatfield/agents/<name>.md` for this project, or `~/.hatfield/agents/<name>.md` for all projects. The frontmatter needs `name` and `description`. The bundled starter agents need `hatfield agents:init` first.

Details: [Agent definitions](agents.md).

## Add a prompt template

Create `<project>/.hatfield/prompts/<name>.md` for this project, or `~/.hatfield/prompts/<name>.md` for all projects. Its file name becomes the `/<name>` command.

Details: [Prompt templates](prompt-templates.md).

## Switch the default model

- In the terminal, the user can run `/model`. It saves the choice as `ai.default_model` in user settings.
- In YAML, set `ai.default_model: <provider>/<model>` to a model that is available.

Details: [Model settings](settings-models.md#selection-keys).

## Add a provider

Add an entry under `ai.providers` with a new provider ID, its `base_url`, `api_key: env:<VARIABLE>` and a `models` map. Only the listed models can be selected. To enable a bundled provider instead, see [enable a bundled provider](settings-models.md#enable-a-bundled-provider).

Details, with a full example: [Model settings](settings-models.md#add-an-openai-compatible-endpoint).

## Install an extension

1. Open the Extensions tab in `hatfield setup` (use `--project` for this project), select the package and choose **Install**.
2. Enable it with **Enabled for parent**, or add its class to `extensions.enabled`.
3. Ask the user to run `/reload` or restart Hatfield.

Details: [Extensions](extensions.md#install).

## Change the theme

Set `tui.theme` to a theme ID in settings, or choose it in `hatfield setup`, Settings tab. Themes are read at startup, so ask the user to run `/reload` or restart Hatfield.

Details: [Themes](themes.md).
