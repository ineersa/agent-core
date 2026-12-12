---
builtin: true
description: Read when choosing hatfield command-line flags or subcommands, such as starting a session with a given model, resuming or listing sessions, limiting tools or skills for one run, signing in to ChatGPT or Grok, or refreshing the provider catalog.
---

# Command-line reference

`hatfield` with no subcommand starts the interactive terminal, the same as `hatfield agent`. Run `hatfield list` to list commands and `hatfield help <command>` for one command's options.

## Start a session: `hatfield agent`

| Flag | Meaning |
|---|---|
| `--cwd=<dir>` | Project directory for settings, sessions and `.hatfield/` files. Defaults to the current directory |
| `--model=<provider/model>` | Model for this session. See [model settings](settings-models.md) |
| `--reasoning=<level>` | `off`, `minimal`, `low`, `medium`, `high`, `xhigh` or `max` |
| `--resume=<session-id>` | Continue a saved session. Find IDs with `hatfield session:list` |
| `--temporary` | Start a session that is deleted when it ends and cannot be resumed. Cannot be combined with `--resume` |
| `--prompt=<text>` | Send this text as the first message of a new session |
| `--tools=<a,b>` | Comma-separated allowlist of tool names the model can see, or `none` for no tool at all. All tools when omitted |
| `--tools-excluded=<a,b>` | Comma-separated tool names hidden from the model |
| `--skills-path=<path>` | Extra skill directory. Repeatable. Always scanned |
| `--skills=<name>` | Load a skill's full body at start. Repeatable |
| `--no-skills` | Skip auto-discovery of project, user and extension skills. `--skills-path` entries still load |
| `--prompt-template=<path>` | Extra prompt template file or directory. Repeatable. Always loaded |
| `--no-prompt-templates` | Skip auto-discovery and `prompts:` settings. `--prompt-template` paths still load |

Examples:

```bash
hatfield agent --cwd=/path/to/project --model=provider/model --reasoning=high
hatfield agent --resume=<session-id>
hatfield agent --prompt="Summarise the open TODOs in this repository"
hatfield agent --prompt="Suggest a commit message for this diff: $(git diff --staged)" --tools=none
```

`--tools=none` must be given alone; `--tools=none,read` fails the command. See [limit the tool set](tools.md#limit-the-tool-set).

`--model` and `--reasoning` apply to that session. On `--resume`, they also save `ai.default_model` or `ai.default_reasoning` to your user settings, which changes the default for future sessions. See [model settings](settings-models.md#selection-keys).

The global `--no-interaction` option skips extension update checks. See [extension updates](extensions.md#auto-update).

## Setup and maintenance

| Command | Purpose |
|---|---|
| `hatfield setup [--project]` | Open the setup screen. `--project` edits the project's settings instead of user settings |
| `hatfield providers:update` | Refresh `~/.hatfield/ai-catalog.yaml` from the bundled catalog and models.dev metadata. See [AI catalog](ai-catalog.md) |
| `hatfield agents:init [--force]` | Copy the bundled agent definitions into `~/.hatfield/agents/`. Existing files are not overwritten unless `--force` is given |
| `hatfield completion:file-index:refresh` | Rebuild the index used by `@` file mentions now |
| `hatfield cache:installed:cleanup [--install-dir=<dir>] [--dry-run]` | Remove unused installed-version caches. `--install-dir` also removes inactive version files in that directory. `--dry-run` lists removals without deleting. Run it with `--dry-run` first |

`agents:init --force` overwrites only the bundled filenames, such as `reviewer.md`. Your other agent files are kept.

## Sign in to providers

| Command | Purpose |
|---|---|
| `hatfield auth:chatgpt login [--consent] [--no-browser] [--manual]` | Sign in to ChatGPT. Add `--consent` to enable ChatGPT plan usage |
| `hatfield auth:chatgpt refresh` | Renew ChatGPT credentials |
| `hatfield auth:chatgpt disconnect` | Remove the ChatGPT account |
| `hatfield auth:grok [--no-browser] [--timeout=300] [--port=56122] [--refresh]` | Sign in to Grok, or with `--refresh` renew saved credentials |
| `hatfield mcp:auth <server> [--no-browser] [--machine-output]` | Authorize an HTTP MCP server with OAuth. See [MCP](mcp.md) |
| `hatfield mcp:logout <server> [--machine-output]` | Delete local OAuth credentials for an HTTP MCP server |

- `--no-browser` prints the sign-in URL instead of opening a browser.
- `--manual` (ChatGPT) asks you to paste the full callback URL instead of waiting on a local listener.
- `--consent` applies to `login` only. A sign-in without it is saved, but ChatGPT plan usage stays disabled and requests fail with `ChatGPT plan usage is disabled`. Run `hatfield auth:chatgpt login --consent` to enable it.
- `--timeout` (Grok) is the seconds to wait for the browser callback. `--port` is the local callback port.

## Sessions

```bash
hatfield session:list --json --cwd=/path/to/project --limit=5
hatfield session:list --since=2026-11-11T00:00:00Z --query=restoration
hatfield session:cache:inspect <session-id>
```

| Option | Meaning |
|---|---|
| `--json` | Print the versioned JSON catalog |
| `--cwd=<dir>` | Project whose sessions to list. Defaults to the current directory |
| `--since=<time>`, `--until=<time>` | RFC 3339 bounds on activity time |
| `--query=<text>` | Substring of the session title or ID |
| `--limit=<n>` | Page size, 1 to 200. Default `50` |
| `--offset=<n>` | Rows to skip. Default `0` |

`session:cache:inspect <session-id>` reports prompt-cache usage for one session. For request fingerprints, set `HATFIELD_WRITE_PROMPT_CACHE_DIAGNOSTICS` as described in [settings](settings.md#environment-variables). See also [sessions](session-storage.md).

## Editor integration

`hatfield acp` starts the Agent Client Protocol server for editors. It accepts `--cwd`, `--tools`, `--tools-excluded`, `--model`, `--reasoning` and `--temporary`, with the same meaning as for `hatfield agent`. See [ACP agent](acp.md).

## Help and version

- `hatfield list` lists the available commands.
- `hatfield help <command>` shows one command's options.
- `hatfield --version` prints the installed release.
