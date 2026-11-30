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

`tool()` returns a complete response. Check `isError`, then use
`structuredContent` if the key exists, even when its value is `null`; otherwise
use the `content` blocks. The present structured value is the entire selected
payload, not an addition to `content`. Native structured values can be maps,
lists, scalars, or null. For example, `session_store` loads return the stored
value directly in `structuredContent`.
Native tools expose recovery guidance in `details` when available. MCP results
retain the SDK response, including explicit `null`, content and metadata. In
PHP the top-level result is an associative array; nested MCP JSON objects are
`stdClass`, and JSON lists are arrays. Native tool maps use associative arrays. A
server-reported error is data, not a transport exception. Owner cancellation and
broker failures can still throw `RuntimeException`.

Receiving MCP objects does not make them valid final script returns or
`toon_encode()` inputs: both reject objects, including objects nested in arrays.
Select scalar fields into arrays, or explicitly convert collected MCP values:

```php
$plain = json_decode(json_encode($collected, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
return $plain; // Also suitable for toon_encode($plain).
```

This conversion intentionally loses JSON object-versus-array distinctions
(for example, both `{}` and `[]` become an empty PHP array).

A script's final return is rendered as text, subject to normal output capping.
Attachment-shaped fields in that value are data, not instructions to attach files.
`view_image` returns an `image_ref` content block with file metadata, not image bytes.
A script that returns this block returns data without attaching the image.
Call `view_image` directly when the model needs to see it.

Enable `tools.code_mode.enabled: true` in settings and restart Hatfield. The tool
accepts a PHP **function body** in `script`, not a file path. It is useful for
multi-step tool work whose intermediate results do not need model interpretation.
For a single call, image, human question or child-agent operation, use direct tools.

Example script to collect small excerpts without returning every intermediate:

```php
$excerpts = [];
foreach (['composer.json', 'config/bundles.php'] as $path) {
    $response = tool('read', ['path' => $path, 'offset' => 1, 'limit' => 10]);
    $excerpts[$path] = $response['content'];
}
return $excerpts;
```

`tool()` accepts a registered runtime name and argument array, including MCP names.
Nested Bash puts its usual outcome map in `structuredContent`; check the
response status and read `exit_code` and `output` from that map. Nested Bash
uses the 8 MiB serialized reply limit rather than the model's presentation cap.
You cannot request background Bash inside a script; background the script itself
if necessary. Use `json_decode()`, `toon_decode()` or `toon_encode()` explicitly
when appropriate.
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

Task-workflow tools, `memory_search`, `recall`, and `agent_retrieve` put their
machine-readable map in `structuredContent`. For example,
`return tool('read_task', ['task' => '711'])['structuredContent']['task']['title'];`.
Structured error responses retain their payload: an ambiguous `recall` can
include candidate IDs. Registered extension invocations expose the same map
separately; MCP bridges return it as MCP `structuredContent`.

The TUI renders structured fields directly. Provider adapters serialize the
value only when their wire protocol requires text. Existing output caps still
apply to native tools: an oversized direct result can become a retained-output notice rather
than retaining a second uncapped inline value. MCP responses use the SDK serialization without Hatfield output capping.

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
