---
builtin: true
description: Read when choosing a Hatfield tool or tool surface, using the hatfield CLI or nested tool calls, interpreting capped or failed tool output, or finding optional tools.
---

# Tools

Use the current tool schemas for exact arguments and availability. Agent policy,
extensions and MCP configuration can change the catalog; listing a tool does not
bypass approvals or sandbox it.

## Choose the right tool

How the model reaches a tool depends on the [tool surface](#tool-surfaces).

Every run with the tool calls these itself:

| Tool | Use |
|---|---|
| `bash` | Shell commands with local permissions, timeout and cancellation limits. On the `cli` surface, also reading, writing and editing files. |
| `view_image` | Inspect JPEG/PNG/GIF/WebP content; size/dimension limits apply. |
| `ask_human` | Ask for text, confirmation or a choice; cancellation is not approval. |
| `subagent` | Launch one discovered named role; optional `model`/`reasoning` only when the user asked for them. |
| `agent_resume` | Continue an existing parent-owned child. |
| `agent_retrieve` | Read existing handoff/metadata/history, not launch work. |
| `agent_steer` / `notify_parent` | Native active-child guidance/notices; not human input. |
| `agent_cancel` | Stop a running subagent. |

On the `cli` surface a run with bash runs these with `hatfield tools <tool>` in bash;
on the `direct` surface, or in a run without bash, the model calls them itself:

| Tool | Use |
|---|---|
| `bg_status` | List/log/stop accepted session-owned background Bash. |
| `session_store` | Keep small JSON working values for this conversation and its subagents. |
| `hatfield_docs` | `list` available product guides, then `read` by logical ID. |
| `schedule` | Optional recurring Bash work; enable Scheduling first. |

Only on the `direct` surface, or in a run without bash, does the model have the
file tools. On the `cli` surface with bash it works on files with shell commands.

| Tool | Use |
|---|---|
| `read` | Text files; use `offset` + `limit` for a range. Not images/PDFs. |
| `write` | New files or intentional full replacement; creates parent directories. |
| `edit` | Context-matched changes to existing files; read current context first. |

Task-board, observational-memory and Hatfield 360 tools come from extensions and
appear only when their extension is enabled and configured; see [extensions](extensions.md).
Hatfield 360 adds `list_peers` and `message_peer` in a launched session. In a lead
session it also adds `start_worker`, `read_worker`, `stop_worker`, `resume_worker` and
`close_worker`. These tools are main-only. Use the schema of each tool for its arguments.
Hatfield-owned model-facing arguments use snake_case on CLI and direct/ACP
surfaces. External MCP and third-party extension schemas are used unchanged.
MCP tools use server-advertised runtime names and schemas. See [agents](agents.md),
[MCP](mcp.md) and [background/scheduled work](background-processes.md).

`hatfield_docs` IDs have no `.md` suffix. `list` returns `mcp` for `mcp.md`, and
`read` with `id: "mcp"` loads it. `read` with `mcp.md` is refused as an unknown document.

## Limit the tool set

`hatfield --tools=a,b` shows the model only the listed tools. `hatfield --tools-excluded=a,b`
hides the listed tools. `hatfield acp` accepts the same flags. These filters restrict
what the model sees; they do not sandbox anything.

`hatfield --tools=none` shows the model no tool at all: not the built-in, extension and
MCP tools, not `ask_human`, and none to its subagents. The requests of the model carry no
tool definitions. `none` must be given alone (`--tools=none,read` is refused), and
`--tools-excluded` given beside it changes nothing.

## Tool surfaces

`tools.surface` in [settings](settings.md#tool-surface) chooses how the model reaches
the tools of a run:

- `cli` (default, TUI and headless): the model is offered only `bash`, `ask_human`,
  `view_image` and the agent tools (`subagent`, `agent_resume`, `agent_steer`,
  `agent_retrieve`, `agent_cancel`, `notify_parent`). Every other tool, MCP and
  extension tools included, is reached from bash with the
  [hatfield CLI](#the-hatfield-cli-in-bash). `read`, `write` and `edit` are not
  part of the run at all: bash does their work, and the CLI does not reach them. A
  run or subagent whose tools leave out bash has no CLI, so it is offered all of its
  tools directly, the file tools included.
- `direct`: every tool, `read`, `write`, `edit` and every MCP tool included, is offered
  directly with its schema, and bash has no CLI. ACP sessions always run `direct`,
  whatever the setting says (see [ACP](acp.md)).

Subagents run on the surface of their session. A model call to a tool the run was not
offered is refused with the list of offered tools.

## The hatfield CLI in bash

In the TUI and headless runs, a bash call can run `hatfield`, which reaches the MCP
tools and the other tools of the run that the model does not call directly:

```
hatfield mcp servers
hatfield mcp search <query> [--server <name>] [--limit <n>]
hatfield mcp describe <server>[/<tool>]
hatfield mcp <tool> --query … --limit 5
hatfield tools
hatfield tools bg_status --help
hatfield tools bg_status --action list
hatfield mcp create_issue --title "Bug" --labels '["ui"]' --fields '{"priority":"high"}'
```

Each top-level argument of a tool is a `--flag`, typed from its schema; a list or
object is JSON on its own flag, and the usage line shows its shape (`--labels
<string[]>`, `--fields <{priority?: low|high}>`). An integer or number flag shows
the inclusive bounds its schema declares, each side only when present
(`--limit <integer min=1 max=4000>`, `--offset <integer min=0>`); the prompt's
tool list, `hatfield tools` and `--help` print the same line. An argument without a type
(`<json>`) takes any JSON value, and a value that is not JSON stays a plain string:
`--value abc` is the string `abc`, `--value 123` the number, `--value '"123"'` the
string `"123"`. A flag is given once. There are
no positional arguments. `hatfield mcp` reaches MCP tools only, `hatfield tools`
the others. A name `hatfield tools` does not list, such as bash, the file tools,
`ask_human`, `view_image` or the agent tools, is an unknown tool:
`Unknown tool "<name>". List them with: hatfield tools.`, exit `2`.

For a long or multiline argument, replace `--name value` with `--name:stdin`.
The CLI reads one nonempty UTF-8 value (up to 256 KiB) before sending the call.
Newlines, including a final newline, are preserved. The same schema typing applies,
so use JSON for a list or object. A quoted heredoc keeps the shell from expanding
`$variables` or backticks:

```bash
hatfield tools update_task --task 7 --body:stdin < issue.md
hatfield mcp create_issue --title "Bug" --body:stdin <<'EOF'
## Reproduction
Run `example` with $HOME unset.
EOF
```

`hatfield mcp servers` lists every MCP server in the run's scope with its state:
`connected`, `connecting` while it starts, `needs_auth`, or `failed` with the
server's own error, and the number of its tools the run may call. A server with no
tools is listed too.

`mcp` and `tools` are ordinary Hatfield commands, listed by `hatfield list`.
`hatfield mcp --help` and `hatfield tools --help` print their short help as plain
lines. Every other `hatfield` command, `hatfield --help` and `hatfield list`
included, behaves in a session's bash as anywhere else. In a session's bash,
`hatfield` passes a tool's flags through unchanged. Run by hand, outside a
session, put `--` before the tool and its flags (`hatfield tools -- bg_status
--action list`); without it the console reads them as its own options. Outside a
session's bash call the commands answer that no bash call owns them (exit `3`).

On success a call prints the tool's result on stdout: its data as JSON, for `jq`
(`hatfield mcp list_issues --state open | jq '.[].title'`), or its text unchanged
when the tool returns text. A native or extension tool's data is its structured
content, always JSON, so a stored string prints quoted (`"abc"`), or its raw value;
an MCP tool's is the server's `structuredContent`, and without one the call prints
the result's text, with resource text and saved-image references. CLI discovery lists,
descriptions and help remain TOON; data returned by tools does not. For example,
`hatfield tools bg_status --action list | jq '.processes'` and
`hatfield tools hatfield_docs --operation list | jq '.documents[].id'` both read JSON.
`hatfield_docs --operation read` still returns Markdown text.
Errors, refusals and usage errors are TOON on stderr, so stdout carries only a
success; the model still sees them, since bash merges both. The exit code tells
the cases apart: `0` the tool returned, `1` the call failed (`error`, `hint`,
`retryable`, with the tool's own error text), `2` usage (unknown tool or flag, bad
JSON, invalid arguments), `3` refused (no running bash call owns it, a tool of the
other group, or a hook stopped the call, with the hook's own message). A bash call backgrounded while a `hatfield` call runs keeps that call
running when the turn is cancelled.

A `hatfield` call belongs to the bash call that runs it and ends with it: bash's
timeout or the run's cancellation stops it. Approval applies once, to the bash
command: an extension hook that would ask a human inside a `hatfield` call denies
it instead (exit `3`, with the hook's message), and a tool that returns a deferred
or interactive result fails (exit `1`). Such tools only run on the `direct`
[tool surface](#tool-surfaces). A backgrounded bash call keeps the tools of the turn that started it.
A scheduled bash job has no owning call, so `hatfield` refuses it. A `hatfield`
call is not a separate tool call in the session history; the bash call's command
and output are. Other `hatfield` commands run in bash as usual, with the same
Hatfield build as the session. ACP sessions offer every tool directly and have no CLI (see
[ACP](acp.md)).

When the run has bash, the model learns the CLI from its system prompt. Its
`<hatfield_cli>` section describes the commands and exit codes, the same text in
every run, then lists, one line each, the tools of the run's tool set that
`hatfield tools` reaches: the call with its flags, then the first sentence of the
tool's description. A subagent's list follows its own tools. The `<mcp_servers>`
section lists the MCP servers in the run's scope from `mcp.json` alone: each by its
name and configured description, or by name alone when it has none. Use
`hatfield mcp servers` for their state. ACP sessions get none of this.

## Output and failures

Oversized text returns a bounded preview plus a saved-file inspection reference.
Follow the returned range-reading instructions; do not repeat the full original
read. Saved tool-output files are temporary and can expire while their notices
remain in session history. Copy important results into an intentional project
artifact if they must survive restart.

A tool failure can happen after side effects. Inspect the workspace, logs and
returned artifact references before retrying; failure does not imply rollback.
Error redaction is not a reason to include prompts, credentials or environment
values in diagnostics.

`edit` waits at most five seconds for exclusive access to the target inode. If
contention persists, it fails with `E_PATCH_LOCK_TIMEOUT` without modifying the
file and logs a structured warning; it does not schedule a delayed edit or retry
automatically. Investigate the competing writer before retrying.

## Bash results and timeouts

The model receives Bash results as plain text. A successful command returns its
combined stdout and stderr. A nonzero exit returns `Command failed with exit code
N.` followed by the output and is marked unsuccessful. Capped output returns a
notice naming the retained command log and a bounded tail; read the log in
parts or search it, not whole. Uncapped command output is returned verbatim for both zero and
nonzero exits. Only tool execution exceptions, not command output, pass through
diagnostic sanitization. Avoid printing secrets.

The same result carries a structured outcome for the TUI and the CLI:
`state: completed`, `output`, an integer `exit_code` and `pid`, and
`output_truncated` plus `output_path`. When output is capped, `output` is a
bounded preview and `output_path` points to the retained command log; otherwise
`output_truncated` is false and `output_path` is null. The output cap bounds both
the model text and the `output` field. When Bash hits its log read bound or model cap,
the notice includes a line-aware head and tail preview (marking unavoidable partial
lines), the exact omitted byte range, and a bounded byte-range command to read the
omitted span from the saved file. If the tail sample contains NUL bytes, it suggests
inspecting a small hex sample instead.

An accepted background call tells the model the PID and how to inspect or stop
the process with `bg_status`, and reports `state: backgrounded` and `pid` as its
structured outcome; completion is notified separately. Supervision failures,
cancellation and timeouts retain their diagnostics instead of reporting a
completed command.

Foreground Bash uses `tools.bash.default_timeout_seconds` (30 by default) when `timeout`
is omitted. An explicit `timeout` above `tools.bash.max_timeout_seconds` is rejected with
a validation error when that maximum is set. Once backgrounded, Bash honors an explicit timeout
from launch. If `timeout` is omitted, the configured maximum applies from launch;
without a configured maximum there is no background deadline.

Bash commands and MCP stdio servers without their own `env` do not
inherit Hatfield's internal variables. `HATFIELD_SESSION_ID` is kept. `APP_ENV` and
`APP_DEBUG` are unset, so set them in the command when it needs them. Bash commands
receive the session's [scratch directory](#scratch-directory) as `HATFIELD_SCRATCH_DIR`.

## Session working values

`session_store` supports `save` (with `key` and `value`), `load` and `delete`
(with `key`), `list`, and `clear`. A load returns the value itself, including
`null`; a missing key is an error on load and harmless on delete. List returns
keys and sizes, not values. Clear removes all entries for the conversation.

Each value can use up to 262,144 serialized UTF-8 bytes. Keys and serialized
values together can use up to 1,048,576 bytes. Failed saves preserve the previous
value; nothing is evicted. The store is shared with subagents and survives
compaction and resume. Updates take effect immediately and are not rewound with
history. Deleting the owning session removes its
store. Use files in the scratch directory for large data; storing a path does
not keep that file alive.

## Scratch directory

Each session has one scratch directory for working files: large intermediate
results, generated helper scripts and data handed between steps. The model is
told its path in its system prompt, and `bash` commands receive it as
`$HATFIELD_SCRATCH_DIR`. Subagents use their session's
directory, so a child can hand a large result to its parent as a file.

The directory is under the system temp directory, outside the project, so its
files never show in `git status`. Its name combines the session ID with a value
unique to the project, so sessions of different projects or worktrees
never share one. Hatfield creates it readable only by you. If the path already
exists as a symbolic link, as something other than a directory, or owned by
another user, Hatfield refuses it: the model is told the reason, commands get no
variable, and the session continues without a scratch directory.

The files are temporary. Ending or resuming an ordinary session keeps them;
the system's own clearing of its temp directory, usually at reboot, removes
them. A session resumed after that gets a new, empty directory. A temporary
session removes its directory when it is deleted. Nothing restricts commands to
this directory; it is a convention.

## Tool failures

Tool failures reach the model as the original diagnostic. When the tool supplies
a hint, a `Hint:` line follows; when the failure is retryable, a `Retryable: yes`
line follows that.

Related: [settings](settings.md), [human input](human-input.md),
[approvals](approvals.md), [sessions](session-storage.md).
