---
builtin: true
description: Read when choosing a Hatfield tool or tool surface, using the hatfield CLI or nested tool calls, interpreting capped or failed tool output, or finding optional tools.
---

# Tools

Use the current tool schemas for exact arguments and availability. Agent policy,
extensions and MCP configuration can change the catalog; listing a tool does not
bypass approvals or sandbox it.

## Choose the right tool

| Tool | Use |
|---|---|
| `read` | Text files; use `offset` + `limit` for a range. Not images/PDFs. |
| `write` | New files or intentional full replacement; creates parent directories. |
| `edit` | Context-matched changes to existing files; read current context first. |
| `view_image` | Inspect JPEG/PNG/GIF/WebP content; size/dimension limits apply. |
| `bash` | Shell commands with local permissions, timeout and cancellation limits. |
| `bg_status` | List/log/stop accepted session-owned background Bash. |
| `ask_human` | Ask for text, confirmation or a choice; cancellation is not approval. |
| `session_store` | Keep small JSON working values for this conversation and its subagents. |
| `code_mode` | No longer offered on either [tool surface](#tool-surfaces); it is being removed. |
| `hatfield_docs` | `list` available product guides, then `read` by logical ID. |
| `subagent` | Launch one discovered named role; optional `model`/`reasoning` only when the user asked for them. |
| `agent_resume` | Continue an existing parent-owned child. |
| `agent_retrieve` | Read existing handoff/metadata/history, not launch work. |
| `agent_steer` / `notify_parent` | Native active-child guidance/notices; not human input. |
| `agent_cancel` | Stop a running subagent. |
| `schedule` | Optional recurring Bash/code-mode work; enable Scheduling first. |

Task-board, observational-memory and Hatfield 360 tools come from extensions and
appear only when their extension is enabled and configured; see [extensions](extensions.md).
Hatfield 360 adds `list_peers` and `message_peer` in a launched session. In a lead
session it also adds `start_worker`, `read_worker`, `stop_worker`, `resume_worker` and
`close_worker`. These tools are main-only. Use the schema of each tool for its arguments.
MCP tools use server-advertised runtime names and schemas. See [agents](agents.md),
[MCP](mcp.md) and [background/scheduled work](background-processes.md).

`hatfield_docs` IDs have no `.md` suffix. `list` returns `mcp` for `mcp.md`, and
`read` with `id: "mcp"` loads it. `read` with `mcp.md` is refused as an unknown document.

## Limit the tool set

`hatfield --tools=a,b` shows the model only the listed tools. `hatfield --tools-excluded=a,b`
hides the listed tools. `hatfield acp` accepts the same flags. Neither surface offers
`code_mode`, and `--tools` cannot bring it back. These filters restrict what the model
sees; they do not sandbox anything.

## Tool surfaces

`tools.surface` in [settings](settings.md#tool-surface) chooses how the model reaches
the tools of a run:

- `cli` (default, TUI and headless): the model is offered only `bash`, `ask_human`,
  `view_image` and the agent tools (`subagent`, `agent_resume`, `agent_steer`,
  `agent_retrieve`, `agent_cancel`, `notify_parent`). Every other tool, MCP and
  extension tools included, is reached from bash with the
  [hatfield CLI](#the-hatfield-cli-in-bash). `read`, `write` and `edit` are not
  offered; bash does their work. A run or subagent whose tools leave out bash has no
  CLI, so it is offered all of its tools directly.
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
<string[]>`, `--fields <{priority?: low|high}>`). An argument without a type
(`<json>`) takes any JSON value, and a value that is not JSON stays a plain string:
`--value abc` is the string `abc`, `--value 123` the number, `--value '"123"'` the
string `"123"`. A flag is given once. There are
no positional arguments. `hatfield mcp` reaches MCP tools only, `hatfield tools`
the others; bash, the file tools, `code_mode`, `ask_human`, `view_image` and the
agent tools are refused, since the model calls them directly.

On success a call prints the tool's result on stdout: its data as JSON, for `jq`
(`hatfield mcp list_issues --state open | jq '.[].title'`), or its text unchanged
when the tool returns text. A native or extension tool's data is its structured
content, always JSON, so a stored string prints quoted (`"abc"`), or its raw value;
an MCP tool's is the server's `structuredContent`, and without one the call prints
the result's text, with resource text and saved-image references. Lists, descriptions and help are TOON.
Errors, refusals and usage errors are TOON on stderr, so stdout carries only a
success; the model still sees them, since bash merges both. The exit code tells
the cases apart: `0` the tool returned, `1` the call failed (`error`, `hint`,
`retryable`, with the tool's own error text), `2` usage (unknown tool or flag, bad
JSON, invalid arguments), `3` refused (no running bash call owns it, a direct tool,
a tool outside the run's allowlist, or a hook stopped the call, with the hook's own
message). A bash call backgrounded while a `hatfield` call runs keeps that call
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

When the run has bash, the model learns the CLI from its prompt. Bash's guidelines
in the system prompt describe the commands and exit codes, the same text in every
run. A `<hatfield_tools>` context message lists, one line each, the tools of the
run's tool set that `hatfield tools` reaches: the call with its flags, then the
first sentence of the tool's description. A subagent's list follows its own tools.
`<mcp_servers>` lists the configured MCP servers in scope, whatever their
`discovery` setting, and points at `hatfield mcp search` and `hatfield mcp describe`.
ACP sessions get none of this.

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
file and logs a structured error; it does not schedule a delayed edit or retry
automatically. Investigate the competing writer before retrying. This limit also
applies to `replace()` and `replace_all()` called from `code_mode`; it is an edit-lock
limit, not a general nested-tool deadline.

## Bash results and timeouts

The model receives Bash results as plain text. A successful command returns its
combined stdout and stderr. A nonzero exit returns `Command failed with exit code
N.` followed by the output and is marked unsuccessful. Capped output returns a
notice naming the retained command log and a bounded tail; inspect the log with
a bounded `read`. Uncapped command output is returned verbatim for both zero and
nonzero exits. Only tool execution exceptions, not command output, pass through
diagnostic sanitization. Avoid printing secrets.

The same result carries a structured outcome for scripts and the TUI:
`state: completed`, `output`, an integer `exit_code` and `pid`, and
`output_truncated` plus `output_path`. When output is capped, `output` is a
bounded preview and `output_path` points to the retained command log; otherwise
`output_truncated` is false and `output_path` is null. The output cap bounds both
the model text and the `output` field. The code-mode reply limit still applies
to the full serialized reply.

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

Bash commands, code-mode scripts, and MCP stdio servers without their own `env` do not
inherit Hatfield's internal variables. `HATFIELD_SESSION_ID` is kept. `APP_ENV` and
`APP_DEBUG` are unset, so set them in the command when it needs them. Bash and
code-mode scripts receive the session's [scratch directory](#scratch-directory) as
`HATFIELD_SCRATCH_DIR`.

## Session working values

`session_store` supports `save` (with `key` and `value`), `load` and `delete`
(with `key`), `list`, and `clear`. A load returns the value itself, including
`null`; a missing key is an error on load and harmless on delete. List returns
keys and sizes, not values. Clear removes all entries for the conversation.

Each value can use up to 262,144 serialized UTF-8 bytes. Keys and serialized
values together can use up to 1,048,576 bytes. Failed saves preserve the previous
value; nothing is evicted. The store is shared with subagents and survives
compaction and resume. Updates take effect immediately, even if the script later
fails, and are not rewound with history. Deleting the owning session removes its
store. Use files in the scratch directory for large data; storing a path does
not keep that file alive.

## Scratch directory

Each session has one scratch directory for working files: large intermediate
results, generated helper scripts and data handed between steps. The model is
told its path at the start of the session, and `bash` commands receive it as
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

## code_mode

Code mode is no longer offered on either [tool surface](#tool-surfaces), and
`tools.code_mode.enabled` has no effect; code mode is being removed. The rest of
this section describes it as it was.

### Tool surface

When code mode is on, the model is given only the direct tools: `code_mode`,
`ask_human`, `schedule`, `bg_status`, `view_image`, `subagent`, `agent_resume`,
`agent_steer`, `agent_retrieve`, `agent_cancel` and `notify_parent`, and also
`bash`, which stays the function `bash()` in scripts too, and the MCP tools of
`direct` servers. Built-in tools with a script function (`read`, `write`, `replace`, `replace_all`, `session_store`, `hatfield_docs`) stay available only from scripts. `edit` and any other tool without a script function are not available while code mode is on. MCP tools of `codemode` servers are reached through `mcp_tool()`. The same applies to a subagent whose
tool set includes `code_mode`. With code mode off, nothing changes.

Inside a script:

- Built-in tools other than the direct ones are PHP functions: `read()`,
  `write()`, `bash()`, `replace()`, `replace_all()`, `session_store()` and
  `hatfield_docs()`. The bundled extensions add functions for their tools
  (task workflow, observational memory, Hatfield 360) when installed. A context
  message declares the functions of the conversation's tool set, with a docblock
  and `@return` shape for each.
- `replace($path, $old, $new)` replaces one exact occurrence and fails, leaving
  the file unchanged, when the text is missing or occurs more than once.
  `replace_all()` replaces every occurrence. Both return
  `['replacements' => N, 'lines' => [...]]`, the start lines in the updated file.
  `edit` is not reachable from scripts.
- `mcp_tool(name, arguments)` calls MCP tools only, of any `discovery`
  setting; MCP tools have no functions. See
  [MCP](mcp.md#discover-mcp-tools-in-code-mode). Every other tool is a function, a direct tool, or not reachable from
  scripts, such as an extension tool that supplies no runtime definition. `edit`
  is not executable at all with code mode on.
- Functions take positional or named arguments as declared. A `null` argument
  counts as omitted, so `session_store('save', $key, null)` cannot store `null`.
  Wrong argument names, counts or types throw `ArgumentCountError` or `TypeError`
  before the tool runs. A failed call throws `ToolError`, a `RuntimeException` whose
  readonly `$hint` and `$retryable` carry the tool's hint and retry flag.

If code mode is enabled but no PHP CLI can run scripts (a fused binary with no
`php` on PATH), Hatfield keeps the normal tool surface, logs a warning and shows
a notice in the startup summary.

`bg_status` covers background Bash only. Background scripts are listed and
stopped from `/bg`; their completion is reported automatically.

### Results and errors

Broker delivery can repeat a nested tool request. Individual tools own idempotency if they need it.

Functions and `mcp_tool()` preserve native tool values: strings stay strings (even if they look
like JSON), and scalars and arrays keep their types. A status field inside a
successful value is data, not an exception.

For a tool result, functions return its structured content when the tool supplies
any, or when the tool declares an output schema and the call succeeds (then
`null` is returned as `null`). Otherwise it returns the tool's text, joined from
its text parts.

An MCP tool returns the complete MCP result as a PHP array, without `_meta`.
Read `$result['content']` for the ordered protocol content blocks and
`$result['isError']` for the server's outcome. If the server included a
`structuredContent` field, it is available at `$result['structuredContent']`
(including an explicit `null`). For example:

```php
$result = mcp_tool('catalog_lookup', ['id' => 'example']);
return $result['isError'] ? $result['content'] : ($result['structuredContent'] ?? $result['content']);
```

The declared output schema applies to the server's `structuredContent` value,
not to the result envelope. Hatfield validates the original JSON shape before
converting objects to PHP arrays. Structured results reach scripts as PHP arrays,
so an empty JSON object and empty list are both `[]`; a script that must send an
empty object to another tool must construct it explicitly. Image and audio blocks
replace `data` with `path` and `bytes`; embedded blobs replace `blob` with those
fields inside `resource`. The path identifies the original decoded file. When no
text is available, the model sees the server’s `structuredContent` as JSON, if supplied.

A server-reported tool error (`isError: true`) is still a result. Transport
failures, cancellation, and schema mismatches throw `RuntimeException` inside
the script. An invalid structured result never falls back to text.

For MCP discovery inside scripts:

- `searchTools(string $query, ?string $server = null, int $limit = 20)` returns `matches` (name, server, description) and `truncated`. It searches all MCP tools permitted in the current run. A `null` or blank `$server` searches every permitted server.
- `describeTool(string $name)` takes the exact runtime name from a match and returns its name, server, description, `inputSchema`, and `outputSchema` (or `null` if absent).
- `describeServer(string $server, int $limit = 20)` takes the configured server alias and returns its description, permitted `toolCount`, bounded `tools` summaries, and `truncated`.

Limits are 1–100. Unknown and unauthorized names fail the same way. The helpers don't change permissions or declarations. `mcp_tool()` invokes a discovered tool by the returned runtime name.

The discovery helpers are PHP functions, not tools, so `mcp_tool()` does not reach them.

A script's final return is rendered as text, subject to normal output capping.
Attachment-shaped fields in that value are data, not instructions to attach files;
images reach the model only through the direct `view_image` tool, which scripts
cannot call.

Scripts are stateless between calls. To carry a large value to a later script,
write it to a file under `getenv('HATFIELD_SCRATCH_DIR')` and return only its
path or a summary; the later script reads just the part it needs. See
[Scratch directory](#scratch-directory).

Enable `tools.code_mode.enabled: true` in settings and restart Hatfield. The tool
accepts a PHP **function body** in `script`, not a file path; a leading `<?php`
and a trailing `?>` are dropped, and script line numbers still count from the
source as written. It is useful for
multi-step tool work whose intermediate results do not need model interpretation.
Images, human questions, schedules, background status and child agents are direct
tools only; see [tool surface](#tool-surface).

Example script to collect small excerpts without returning every intermediate:

```php
$excerpts = [];
foreach (['composer.json', 'config/bundles.php'] as $path) {
    $excerpts[$path] = read($path, offset: 1, limit: 10);
}
return $excerpts;
```

Values stay as returned; strings are not implicitly decoded. `read()` returns
text. `bash()` returns the completed map described above; check
`$result['exit_code']` and read `$result['output']`, even for a nonzero exit.
Nested Bash uses the 8 MiB serialized reply limit rather than the model's
presentation cap, and retains a command log when the output cannot fit.
`bash($command, backgrounded: true)` starts a tracked
background job and returns `['state' => 'backgrounded', 'pid' => N]` (or the
completed map if the command finished first). The job belongs to the session,
outlives the script, appears in `bg_status` and `/bg`, and sends one completion
notice. Use it instead of `nohup` or `&`. Scheduled scripts cannot start
background Bash. Use `json_decode()`,
`toon_decode()` or `toon_encode()` explicitly when appropriate. Nested failures
throw `ToolError` (a `RuntimeException`); catch only when you can handle/report the failure.
Return JSON-compatible scalars/arrays. Objects, resources, closures, non-finite
floats, invalid UTF-8 and cycles fail. Missing/null returns show `null`;
`exit`/`die` without a return is not successful completion.

| Argument | Default | Maximum |
|---|---|---|
| `timeout_seconds` | `1800` | No tool-specific cap |
| `memory_limit_mb` | `256` | `1024` |
| `backgrounded` | `false` | Boolean |

The foreground default and remaining parent tool budget apply until background
acceptance. After acceptance only an explicit deadline applies, measured from
launch. Nested handlers observe the current script deadline through cooperative
cancellation, not a fixed per-call timeout. Cancellation does not preempt
synchronously blocking code.
Stdout/stderr accompany the return value; large diagnostics use saved artifacts
and normal output caps. Prefer a small final `return` to dumping intermediates.

Use `notify_owner(string $message)` to submit an intermediate notice from a
running script. The message must be nonblank UTF-8 and at most 8,192 bytes.
The helper returns `['status' => 'submitted', 'notice_id' => ...]` or a
structured refusal with `status: refused` and a `reason`. Submission does not
promise delivery, consumption, or a response. It does not interrupt a
foreground tool wait or replace the script's final result.

The owner comes from the invocation, including for background, scheduled,
and child-owned scripts. This is not `notify_parent`: existing mailbox
rules determine when the owner sees the notice and whether it is forwarded.

### Structured tool results

Some tools return structured data next to their text. The model reads the text. Scripts
read the structured value as PHP data, so read its fields directly and do not decode
JSON or TOON. For example, `return read_task('example-id')['task']['title'];`.
Task-workflow tools, `memory_search`, `recall`, `agent_retrieve` and Bash return
structured content. A result with no text reaches the model as JSON.

A call returns structured content even when the outcome is an error. For example,
an ambiguous `recall` can carry candidate IDs for a retry, and a failed Bash command
still returns its exit code. Execution exceptions still throw with the original
diagnostic. Output caps apply to both the text and the structured content.

Tool failures reach the model as the original diagnostic. When the tool supplies
a hint, a `Hint:` line follows; when the failure is retryable, a `Retryable: yes`
line follows that.

### Trust and unsupported operations

Raw PHP filesystem/process functions bypass toolbox hooks and approvals. Use
the tool functions for audited operations. Code mode inherits a launcher sandbox such as
bubblewrap; it does not create one. Checkout/PHAR use their launching PHP CLI;
fused native builds require `php` on PATH.

The direct tools are unsupported inside code mode. Call them directly.
Canonical PHP scripts in the session runtime use the broker for nested tool
calls and do not depend on the worker that launched them. A script that loses
its PHP process cannot resume, and an interrupted tool call may have an unknown
outcome.

Related: [settings](settings.md), [human input](human-input.md),
[approvals](approvals.md), [sessions](session-storage.md).
