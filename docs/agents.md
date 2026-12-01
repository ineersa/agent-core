---
builtin: true
description: Agent definitions, discovery, subagent execution, retrieval, and live view.
---

# Agent Definitions

The **Agents** tab in `hatfield setup` lists definitions with their source path
and shadowing information. Use **F2** to switch to the owning scope before
editing frontmatter, editing the prompt body, or deleting a definition. Definitions
outside the owning scope remain read-only. Setup preserves the body on metadata edits and asks for confirmation before
deletion, showing the exact target and any definition that would become active.
Deleting an agent removes only its definition file.
Bundled agents installed by `agents:init` can be edited or deleted in User scope.
Discovery does not recreate deleted agent files. Explicitly running `agents:init`
can reinstall missing files; `agents:init --force` can overwrite edits. Bundled
agents do not pin a model or reasoning level; installed user overrides are preserved.
Known tools, skills and extensions use multiselects, retaining unavailable current
entries. Raw tool selectors remain available for custom/MCP expressions.

Named child-agent roles live in Markdown files with YAML frontmatter. The
model-visible `subagent` tool launches one child per call. Submit independent
calls together for concurrent execution through the normal tool scheduler.
Launches wait in the foreground by default. Set `backgrounded: true` for an acknowledgement and a later handoff, or use Ctrl+B while a child invocation runs.

Settings keys: [settings-agents.md](settings-agents.md). Sessions/artifacts: [session-storage.md](session-storage.md).

## File format

```markdown
---
name: scout
description: Fast read-only codebase reconnaissance
tools:
  - read
  - bash
# Optional fields (see table):
# model: provider/model
# thinking: medium
# skills: [my-skill]
# inheritProjectContext: true
# systemPromptMode: replace   # or append
# extensions:
#   - Ineersa\HatfieldExt\SomeOptional\SomeOptionalExtension
---

# Scout

System prompt body for the child agent…
```

| Frontmatter field | Meaning | Default |
|---|---|---|
| `name` | Launch key (`^[a-z][a-z0-9-]{0,47}$`) | required |
| `description` | Catalog description | required |
| `tools` | Built-in/MCP allowlist; omit to inherit parent-available tools | omit = inherit |
| `model` | Optional child model override | parent/default |
| `thinking` | `off\|minimal\|low\|medium\|high\|xhigh\|max` | parent/default |
| `skills` | Skill name list (loads full bodies; names match case-insensitively; works for on-demand-only skills too — see [skills.md](skills.md)) | `[]` |
| `extensions` | Optional child extension classes (**not** global `extensions.enabled`) | omit = none optional |
| `inheritProjectContext` | Include project context for the child | `true` |
| `systemPromptMode` | `replace` or `append` body vs parent system prompt | `replace` |

MCP entries inside `tools` use `mcp:` selectors — see [mcp.md](mcp.md).

In setup, press Enter on **Model**, **Thinking**, **System prompt mode** or
**Inherit project context** to open a picker. Model and thinking can inherit the parent/default value. The
thinking picker shows levels for the selected model, or the configured default
model when there is no override. In **Extensions**, Space toggles an optional
extension and Enter applies the selection. The list uses parent-enabled classes;
agent always-on extensions are resolved separately.

Body after frontmatter is the child system prompt content.

Remove the obsolete `parallelAllowed` field from custom or previously installed agent
definitions. Unknown frontmatter fields are rejected. Independent tool calls use
normal scheduling and file/worktree ownership rules instead of a per-agent batch mode.

## Discovery

Load order (low → high precedence), non-recursive `*.md`:

1. `~/.agents/`
2. `<cwd>/.agents/`
3. `~/.hatfield/agents/`
4. `<cwd>/.hatfield/agents/`
5. `agents.paths`

Bundled starters (`scout`, `reviewer`, `auditor`, `verifier`, `researcher`, `general-purpose`, `browser`) install with:

```bash
hatfield agents:init
```

The bundled reviewer and auditor produce candidate findings; the verifier
independently checks them. Use [code review](code-review.md) for the
main-orchestrated workflow and safe starter-update instructions.

## `subagent` tool

- Required arguments: `agent` and `task`. Optional boolean `backgrounded` defaults to false. By default each call waits for one child and returns its full handoff inline unless the response exceeds 50,000 characters. There is no `tasks` argument.
- Submit independent `subagent`, `fork`, Bash, or other tool calls together for concurrent execution, subject to available worker capacity and configured tool parallelism. Wait for prerequisites before submitting dependent work.
- Concurrent writers must respect file and worktree ownership. Never assign concurrent writers to the same worktree.
- Responses over 50,000 characters omit inline handoffs and return a notice with artifact references. The full handoffs remain available through `agent_retrieve`.
- Default child denylist includes `hatfield_docs` (`agents.subagent_excluded_tools`). Empty list disables the denylist.
- **Always stripped on every child:** `subagent`, `fork`, and `agent_resume` (no nested child launches/resumes), plus parent-only `agent_steer` and main-only tools such as `agent_cancel`, `get_goal`/`set_goal`/`clear_goal` and `schedule`. Neither an omitted nor an explicit `tools` list can restore them.
- Durable timeout: `agents.subagent_tool_timeout_seconds` (default `86400`, min `60`) schedules deferred-batch interruption. This is not a generic ToolExecutor cap.
- Child extensions: `agents.extensions.always_on` ∪ per-agent frontmatter `extensions` only (does **not** use `forks.extensions.*` or parent `extensions.enabled`).

## Launch versus continue

Use `subagent` with `general-purpose` for a self-contained assignment such as investigating a bug, making a change, and validating it. Give it the facts it needs: it starts with its own prompt and project instructions, not the parent conversation or its compaction summary. The bundled definition explicitly configures its model and thinking level and uses normal child tool permissions. These frontmatter values are independent of `forks.model` and `forks.thinking_level`; removing them restores parent/default inheritance. Include relevant decisions and constraints from the conversation in the assignment.

Use `agent_resume` when an existing child run in the same parent session already contains useful progress or an incomplete handoff. Resume the existing run instead of launching a duplicate child. Identify the run with the artifact/run identifier returned by the earlier launch; across parent sessions, launch a new child with the prior handoff as context.

Do not use `subagent` to continue an existing child, and do not use `agent_resume` as a fresh-task launcher. A resumed child keeps its existing identity and session history; provide a focused continuation instruction.

Child runs cannot resume or launch other children. Resume is same-parent-session scoped. Eligible forks may be resumed with `agent_resume`.

## Active-child communication

| Tool | Arguments | Recipient |
|---|---|---|
| `agent_steer` | `text` and exactly one of `artifact_id` or `agent_run_id` | One active direct child in the current parent session |
| `notify_parent` | `text` | The child's runtime-recorded parent; no destination argument |

Both tools accept nonblank UTF-8 text up to 8,192 bytes. They return a persisted
source-submission receipt, not confirmation that the recipient received, read, or
followed the text. There are no subjects, attachments, urgency flags, inbox views,
or tracked question/reply operations.

Use `agent_steer` to amend a running subagent or fork's task or provide new facts.
It also targets the current active `agent_resume` activity. It cannot resume a
terminal child, and delayed guidance cannot become instructions for a later resume.
Use `agent_resume` explicitly for terminal children instead.

Children may use `notify_parent` for intermediate findings or a change that matters
to the parent. This does not finish the child or release the parent's foreground
tool wait. The child's final handoff still arrives through the existing completion
path. A current running background child's notice may continue a normally completed
main, but never a cancelled or failed main.

Messages enter model context as attributed agent-authored text at a safe boundary.
They do not interrupt provider requests, tools, human approvals, or compaction.
They cannot approve a request, change permissions, cancel work, or act as human
instructions. Human escalation still uses `ask_human`.

`agent_steer` is parent-only. `notify_parent` is available to children only when
their existing tool policy allows it. An explicit child `tools` list must include
`notify_parent`; omitted tools inherit it when otherwise allowed. Exclusions and
approval policy still apply. Neither tool works inside `code_mode`.

Communication uses ordinary tool workers. If all eligible workers are occupied,
submission waits; messaging has no reserved worker or preemption. Backgrounding a
child wait does not create more execution capacity.

## `agent_cancel`

Use `agent_cancel` to stop a running subagent or fork, including one that was
resumed. Only the main agent can use it, with either `artifact_id` or
`agent_run_id` from its current session.

`cancellation_requested` means the native request was submitted, not that the
child has already stopped. Cancellation is cooperative; the child may finish
before the request is applied. Check the normal completion or `agent_retrieve`
for the actual outcome. Background a foreground child wait first if the main
agent needs to run independently and issue the cancellation.

## `agent_resume`

Parent-scoped continuation of an existing terminal child run via `follow_up` on the same child `run_id`.

| Argument | Meaning |
|---|---|
| `artifact_id` | Child artifact id (preferred) |
| `agent_run_id` | Child run UUID (optional alternative / cross-check) |
| `task` | Required continuation instruction |

- Eligible statuses: `completed`, `failed`, `cancelled` when the child run/session is still usable.
- Rejects in-flight artifacts (`running`, `needs_clarification`). Same-parent-current-lifetime forks are resumable; foreign-session, previous-lifetime, and otherwise ineligible targets still fail with actionable errors.
- Refuses oversized children when latest input tokens are near context limit (`min(75% contextWindow, 200k)`; 200k when window unknown).
- Each call resumes one child and returns its full handoff inline. Submit independent calls together for concurrent execution. Responses over 50,000 characters return a notice and artifact references instead.
- Same artifact id is preserved; each finalize appends an immutable handoff under `handoffs/<uuid>.md`.

## `agent_retrieve`

Parent-scoped retrieval for child artifacts:

| Argument | Meaning |
|---|---|
| `artifact_id` | Child artifact id (for example `agent_abc123`) |
| `agent_run_id` | Child run UUID |
| `mode` | `handoff` (default), `metadata`, `events`, `history`, `handoff_history`, `debug` |
| `handoff_id` | Optional handoff uuid for `mode=handoff_history` |
| `limit` | Max rows for events/history (default 20, max 100) |

Provide at least one identifier. Cross-parent retrieval is rejected. Use when a handoff was omitted, a child failed/cancelled/timed out, or you need extra detail — not to re-fetch a successful handoff already returned inline.

`mode=handoff` returns the latest handoff. `mode=handoff_history` lists prior handoffs by default; pass `handoff_id=<uuid>` to fetch one body.

Retrieval results are native structured maps with identity, status, and
mode-specific fields; the model reads the same map as TOON text. History contains
bounded message records, not Markdown rows to parse; debug paths remain relative
and parent-scoped.

Direct `subagent` and `agent_resume` responses give the model a text summary and
carry `structuredContent` with `artifact_id`, `agent_run_id`, `status`, `handoff`,
and `handoff_omitted`. Background acceptance tells the model the child moved to
the background and returns `artifact_id`, `agent_run_id`, and
`status: backgrounded`, with an explanatory message, not a terminal handoff. For an omitted handoff, use
the returned `mode: handoff_history` and `handoff_id` with `agent_retrieve` to
retrieve the original archived body, even after a later resume; the TUI shows retrieval guidance instead
of retaining a hidden body. Inline handoffs support Ctrl+O expansion.

`agent_steer` and `notify_parent` tell the model the submission was persisted
at source, and return a structured `submission_id` and `status: source_accepted`
receipt, not confirmation of delivery or attention.
These four deferred tools remain unavailable inside `code_mode`.

## Subagent live view (parent TUI)

- `/agents-live` — picker of known child runs; Enter opens interactive live view for steering / child HITL.
- `/agents-main` (and `Ctrl+\` toggle) — return to the main agent.
- Transcript cards surface live child progress and remind about `/agents-live`.
- Live view is a dedicated navigation mode: most other slash commands require returning to main first.

## `fork` tool

Shipped model tool for **implementation delegation** to an isolated child with
inherited parent conversation context (snapshot → sanitize → compact → deferred
single-child launch). Distinct from `subagent`. Transport note: `subagent` and
`agent_resume` route to the `agent` Messenger transport; `fork` stays on the
default `tool` transport (see repository `architecture/tools-and-mcp.md`).

| | `subagent` | `fork` |
|---|---|---|
| Purpose | Named roles, exploration/review, parallel tasks | Isolated implementation handoff |
| Context | Child system prompt from agent Markdown | Inherits compacted parent messages |
| Nested children | Nested `subagent`/`fork` **stripped** on every child | Nested `fork` **rejected**; children also lack `subagent` |
| Extensions | `agents.extensions.always_on` ∪ definition `extensions` | `forks.extensions.enabled` |
| Model/thinking | Definition `model`/`thinking` when set | explicit args → `forks.model` / `forks.thinking_level` → parent |
| Concurrency | Independent single-child tool calls use normal parallel scheduling | Prefer ≤3 concurrent forks; never same worktree |

Arguments: required `task`; optional `model`, `thinking`, `backgrounded` (default false).
By default the call waits until the fork completes and returns a dense handoff through deferred tool completion. Set `backgrounded: true` for an acknowledgement and a later handoff. `agent_resume` accepts the same background launch option.

To continue an eligible terminal fork in the same parent session, use `agent_resume` with the fork artifact/run id and a focused follow-up. Do not launch a duplicate `fork` when the existing child context still applies.

Fork settings details: [settings-agents.md](settings-agents.md).

## Related

- Human questions in children: [human-input.md](human-input.md)
- Approvals: [approvals.md](approvals.md)
- MCP tool availability: [mcp.md](mcp.md)
