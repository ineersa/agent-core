---
builtin: true
description: Choose workspace tools, use code mode safely, recover capped output, and find optional tools.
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
| `ask_human` | Ask for text, confirmation or a choice; cancellation is not approval. Unavailable while a session goal is active. |
| `session_store` | Keep small JSON working values for this conversation and its subagents. |
| `code_mode` | Opt-in PHP scripts calling tools through `tool(name, arguments)`. |
| `hatfield_docs` | `list` available product guides, then `read` by logical ID. |
| `get_goal` / `set_goal` / `clear_goal` | Main-only tools to read, replace, or complete/remove the session objective. |
| `subagent` | Launch one discovered named role. |
| `fork` | Launch a child with inherited context; does not create a Git worktree. |
| `agent_resume` | Continue an existing parent-owned child/fork. |
| `agent_retrieve` | Read existing handoff/metadata/history, not launch work. |
| `agent_steer` / `notify_parent` | Native active-child guidance/notices; not human input. |
| `agent_cancel` | Stop a running subagent or fork. |
| `schedule` | Optional recurring Bash/code-mode work; enable Scheduling first. |

Task-board and observational-memory tools come from optional extensions, not every
Hatfield installation. MCP tools use server-advertised runtime names/schemas.
See [agents](agents.md), [MCP](mcp.md) and [background/scheduled work](background-processes.md).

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
applies to edits called from `code_mode`; it is an edit-lock limit, not a general
nested-tool deadline. Maintainer diagnostics are described in the repository's
`docs/datadog.md`, under “Edit lock contention”.

## Bash results and timeouts

A completed Bash call reports `state: completed`, combined stdout and stderr in
`output`, an integer `exit_code` and `pid`, and `output_truncated` plus
`output_path`. When output is capped, `output` is a bounded preview and
`output_path` points to the retained command log; inspect it with a bounded
`read`. Otherwise `output_truncated` is false and `output_path` is null. A
nonzero command exit still reports these fields and is marked unsuccessful. Uncapped command output is
returned verbatim for both zero and nonzero exits: tool execution exceptions,
not command output, use diagnostic sanitization. Avoid printing secrets. The
model cap applies only to the `output` field, not bounded Bash metadata. The
code-mode reply limit still applies to the full serialized reply.
An accepted background call reports only `state: backgrounded` and `pid`;
completion is notified separately. Supervision failures, cancellation and
timeouts retain their diagnostics instead of reporting a completed command.

Foreground Bash uses its configured default when `timeout` is omitted, capped
by any configured maximum. Once backgrounded, Bash honors an explicit timeout
from launch. If `timeout` is omitted, the configured maximum applies from launch;
without a configured maximum there is no background deadline.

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
store. Use files for large data; storing a path does not keep that file alive.

## code_mode

Broker delivery can repeat a nested tool request. Individual tools own idempotency if they need it.

`tool()` preserves native tool values: strings stay strings (even if they look
like JSON), and scalars and arrays keep their types. A status field inside a
successful value is data, not an exception.

For MCP tools, `tool()` returns explicitly supplied structured content (including
`null`); if it is absent, `tool()` returns MCP text. The output schema shown in a
tool's description applies only to structured content, not to fallback text.
Hatfield validates the original JSON against the declared schema, if any, before
converting objects to associative PHP arrays. For example, read a returned object
field as `$result['name']`. After conversion, `{}` and `[]` both become `[]`, and
numeric object keys may become integer array keys, making an object look like a list.
Model-facing MCP text remains separate from the value returned to the script.

Tool invocation failures, including MCP-reported errors, transport failures,
cancellation, and schema mismatches, are catchable as `RuntimeException` inside
the script. An invalid structured result never falls back to text.

For MCP discovery inside scripts:

- `searchTools(string $query, ?string $server = null, int $limit = 20)` returns `matches` (name, server, description) and `truncated`. It searches all MCP tools permitted in the current run, including directly declared tools. A `null` or blank `$server` searches every permitted server.
- `describeTool(string $name)` takes the exact runtime name from a match and returns its name, server, description, `inputSchema`, and `outputSchema` (or `null` if absent).
- `describeServer(string $server, int $limit = 20)` takes the configured server alias and returns its description, permitted `toolCount`, bounded `tools` summaries, and `truncated`.

Limits are 1–100. Unknown and unauthorized names fail the same way. The helpers don't change permissions or declarations. To invoke a discovered tool, pass the returned runtime name to `tool()`.

Call discovery helpers directly as PHP functions, not through `tool()`. Start with a small candidate limit, return only names and short description excerpts from `searchTools()["matches"]`, and use `describeTool()` for the selected tool's full schema before invoking it.

Output-schema metadata preserves JSON object/list distinctions: nested JSON objects are PHP `stdClass` values. The schema root remains an associative array unless that would encode as a list (for example, an empty object). `json_encode()` and a direct `return describeTool(...)` preserve those shapes. This does not change the associative-array contract of ordinary `tool()` execution results.

A script's final return is rendered as text, subject to normal output capping.
Attachment-shaped fields in that value are data, not instructions to attach files.
Even `return tool('view_image', ...)` returns metadata without attaching the image;
call `view_image` directly when the model needs to see it.

Enable `tools.code_mode.enabled: true` in settings and restart Hatfield. The tool
accepts a PHP **function body** in `script`, not a file path. It is useful for
multi-step tool work whose intermediate results do not need model interpretation.
For a single call, image, human question or child-agent operation, use direct tools.

Example script to collect small excerpts without returning every intermediate:

```php
$excerpts = [];
foreach (['composer.json', 'config/bundles.php'] as $path) {
    $text = tool('read', ['path' => $path, 'offset' => 1, 'limit' => 10]);
    $excerpts[$path] = $text;
}
return $excerpts;
```

`tool()` accepts a registered runtime name and argument array, including MCP names.
Values stay as returned; strings are not implicitly decoded. Nested `read`
returns text. Nested `bash` returns the completed map described above; check
`$result['exit_code']` and read `$result['output']`, even for a nonzero exit.
Nested Bash uses the 8 MiB serialized reply limit rather than the model's
presentation cap, and retains a command log when the output cannot fit. You
cannot request background Bash from inside a script; background the script
itself if necessary. Use `json_decode()`,
`toon_decode()` or `toon_encode()` explicitly when appropriate. Nested failures
throw `RuntimeException`; catch only when you can handle/report the failure.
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

Task-workflow tools, `memory_search`, `recall`, and `agent_retrieve` return
native maps from `tool()`. Read their fields directly; do not decode JSON or TOON.
For example, `return tool('read_task', ['task' => '711'])['task']['title'];`.
The canonical response carries `structuredContent`, not an encoded text block
or a duplicate value in `details`. Registered extension invocations expose the
same field; MCP bridges return it as MCP `structuredContent`.

`tool()` returns a valid structured map as data even when the tool marks the
outcome as an error. For example, an ambiguous `recall` result can carry candidate
IDs for a retry. Execution exceptions and content-only error results still throw
with the original diagnostic. For extension `ToolResponseDTO` without a map,
`tool()` returns joined text for text-only content, the original block list for
mixed or non-text content, and `''` for no content. A present empty map takes
precedence over content.

The TUI renders structured fields directly. Provider adapters serialize the
value only when their wire protocol requires text. Existing output caps still
apply: an oversized direct result can become a retained-output notice rather
than retaining a second uncapped inline value.

### Trust and unsupported operations

Raw PHP filesystem/process functions bypass toolbox hooks and approvals. Use
`tool()` for audited operations. Code mode inherits a launcher sandbox such as
bubblewrap; it does not create one. Checkout/PHAR use their launching PHP CLI;
fused native builds require `php` on PATH.

`code_mode`, `subagent`, `fork`, `agent_resume`, `agent_cancel`, `agent_steer`,
`notify_parent` and `ask_human` are unsupported inside code mode. Call them directly. Nested
Bash calls cannot detach; use a direct `backgrounded: true` call for background work.
Canonical PHP scripts in the session runtime use the broker for nested tool
calls and do not depend on the worker that launched them. A script that loses
its PHP process cannot resume, and an interrupted tool call may have an unknown
outcome.

Related: [settings](settings.md), [human input](human-input.md),
[approvals](approvals.md), [sessions](session-storage.md).
