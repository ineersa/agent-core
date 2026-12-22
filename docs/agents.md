---
builtin: true
description: Read when defining, configuring or debugging child-agent roles, including frontmatter, discovery order, subagent tools and the live view.
---

# Agent Definitions

Named child-agent roles live in Markdown files with YAML frontmatter. The
model-visible `subagent` tool launches one child per call. Submit independent
calls together for concurrent execution through the normal tool scheduler.
Launches wait in the foreground by default. Set `backgrounded: true` for an acknowledgement and a later handoff, or use Ctrl+B while a child invocation runs.

Settings keys: [settings-agents.md](settings-agents.md). Sessions/artifacts: [session-storage.md](session-storage.md).
The **Agents** tab in `hatfield setup` lists definitions with their source path. Press **F2** to switch to the owning scope before editing or deleting a definition.

## Set up the bundled agents

Hatfield ships five starter agents: `scout`, `auditor`, `researcher`, `general-purpose` and `browser`. Hatfield does not load them from its install directory. Copy them into `~/.hatfield/agents/` first:

```bash
hatfield agents:init
```

`agents:init` refuses to run when a bundled filename already exists there. `hatfield agents:init --force` overwrites only those bundled filenames, so it discards your edits to them. Discovery does not recreate a bundled file you delete; run `agents:init` again to restore it. The bundled agents do not pin a model or reasoning level.

The [code review](code-review.md) workflow needs `auditor`, so run this command before using `/code-review`.

## Create a custom agent

Add a Markdown file to `<project>/.hatfield/agents/` for one project, or to `~/.hatfield/agents/` for all projects:

```markdown
---
name: strict-reviewer
description: Reviews a change for correctness bugs only. Use after a non-trivial edit.
tools:
  - read
  - bash
thinking: high
---

Review the assigned change for correctness bugs. Report each finding with its file and line, and say what you checked.
```

Only `name` and `description` are required. `name` must match `^[a-z][a-z0-9-]{0,47}$`. Unknown fields are an error. The Markdown body is the child's whole instruction set. A child does not see the parent conversation, so put the facts it needs in its task.

Verify it:

1. Restart Hatfield or run `/reload`. Definitions are read once per process.
2. Open `hatfield setup`, choose **Agents**, and check that the agent is listed with its source path.
3. Check that the parent's context lists it in `<available_agents>`. That list shows only name and description.
4. Launch it with the `subagent` tool, `agent: strict-reviewer`.

## Override a bundled agent

Use the same `name` in a file that loads later. Two options:

- Edit the copy in `~/.hatfield/agents/`. The change applies to every project.
- Add a file with the same `name` to `<project>/.hatfield/agents/`. It overrides the user copy for that project.

Discovery is by name: the file loaded last wins. Project `.hatfield/agents/` loads after `~/.hatfield/agents/`, and `agents.paths` loads after both (see [Discovery](#discovery)).

To stop using a bundled agent, delete its file from `~/.hatfield/agents/`. To restore it, run `hatfield agents:init`.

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
# thinking: high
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
| `tools` | Omit to inherit eligible tools and global MCP tools. A list grants only the tools named; `tools: []` gives a reasoning-only agent no tools. | omit = inherit |
| `model` | Optional child model override | parent/default |
| `thinking` | `off\|minimal\|low\|medium\|high\|xhigh\|max` | parent/default |
| `skills` | Skill name list (loads full bodies; names match case-insensitively; works for on-demand-only skills too — see [skills.md](skills.md)) | `[]` |
| `extensions` | Optional child extension classes (**not** global `extensions.enabled`) | omit = none optional |
| `inheritProjectContext` | Include project context for the child | `true` |
| `systemPromptMode` | `replace`: child system prompt is the definition body plus the child-safe harness only. `append`: also adds the rendered `APPEND_SYSTEM.md` and extension prompt contributors. Neither mode includes the parent `SYSTEM.md`. | `replace` |

Use `mcp:` selectors for MCP tools. For example, `tools: [bash]` grants no MCP access; `tools: [bash, "mcp:*"]` also grants global MCP tools. See [MCP availability](mcp.md#availability-and-child-inheritance).

In setup, press Enter on **Model**, **Thinking**, **System prompt mode** or
**Inherit project context** to open a picker. Model and thinking can inherit the parent/default value. The
thinking picker shows levels for the selected model, or the configured default
model when there is no override. In **Extensions**, Space toggles an optional
extension and Enter applies the selection. The list uses parent-enabled classes;
agent always-on extensions are resolved separately.

Body after frontmatter is the child system prompt content.

Unknown frontmatter fields are rejected. Independent tool calls use normal
scheduling and file/worktree ownership rules, not a per-agent setting.

## Discovery

Load order (low → high precedence), non-recursive `*.md`:

1. `~/.agents/`
2. `<cwd>/.agents/`
3. `~/.hatfield/agents/`
4. `<cwd>/.hatfield/agents/`
5. `agents.paths`

Main reviews the code alongside the bundled auditor and verifies all findings. Use [code review](code-review.md) for the
main-orchestrated workflow and starter-update instructions.

## `subagent` tool

- Required arguments: `agent` and `task`. Optional boolean `backgrounded` defaults to false. By default each call waits for one child and returns its full handoff inline unless the response exceeds 50,000 characters. There is no `tasks` argument.
- Optional `model` (`provider/model`) and `reasoning` (`off|minimal|low|medium|high|xhigh|max`) override the agent definition's `model` and `thinking` for that one child. The model passes them only when the user explicitly asked for a model or reasoning level. A definition cannot pin its model against them.
  - `model` must be an enabled model; an unknown or disabled model is refused with a validation error and no child starts. A `reasoning` value that is not a level is refused the same way.
  - Without `reasoning`, the level resolves as without arguments: the definition's `thinking`, else the parent run's level, then the session and `ai.default_reasoning`.
  - A level the child's model does not offer runs at the nearest one it does, the next level up first (`high` on a model with `low`/`medium`/`xhigh` runs at `xhigh`). This applies whatever the level's source. The completed or failed tool result (`Model: provider/model (reasoning: level)`, also when the handoff is omitted for size) and the subagent card show the model and the level the child runs at. Timeout and cancellation results do not carry the line; the card still shows it.
  - A model without reasoning levels ignores the level; the result and card then show the requested level, which the model does not apply.
  - `agent_resume` takes neither argument: a resumed child keeps the model and level it ran on.
- Submit independent `subagent`, Bash, or other tool calls together for concurrent execution, subject to available worker capacity and configured tool parallelism. Wait for prerequisites before submitting dependent work.
- Concurrent writers must respect file and worktree ownership. Never assign concurrent writers to the same worktree.
- Responses over 50,000 characters omit inline handoffs and return a notice with the child's `agent_id`. The full handoffs remain available through `agent_retrieve`.
- Default child denylist includes `hatfield_docs` (`agents.subagent_excluded_tools`). Empty list disables the denylist.
- **Always stripped on every child:** `subagent` and `agent_resume` (no nested child launches/resumes), plus parent-only `agent_steer` and main-only tools such as `agent_cancel` and `schedule`. Neither an omitted nor an explicit `tools` list can restore them.
- Durable timeout: `agents.subagent_tool_timeout_seconds` (default `86400`, min `60`). When it passes, Hatfield stops the child and the call returns an error result.
- Cancelling the parent also cancels the children its open calls wait for. A backgrounded child keeps running under its original deadline and still reports back.
- Child extensions: `agents.extensions.always_on` ∪ per-agent frontmatter `extensions` only (does **not** use parent `extensions.enabled`).

## Launch versus continue

Use `subagent` with `general-purpose` for a self-contained assignment such as investigating a bug, making a change, and validating it. Give it the facts it needs: it starts with its own prompt and project instructions, not the parent conversation or its compaction summary. The bundled definition pins no model or thinking level and has no `tools` list, so it inherits the parent-available tools and the parent/default model and level. Include relevant decisions and constraints from the conversation in the assignment.

Use `agent_resume` when an existing child run in the same parent session already contains useful progress or an incomplete handoff. Resume the existing run instead of launching a duplicate child. Identify it by the `agent_id` returned by the earlier launch; across parent sessions, launch a new child with the prior handoff as context.

## Child `agent_id`

Each child gets an `agent_id` of a lowercase animal name, a hyphen and four
digits, such as `otter-4821`. It is separate from the agent definition name
(`scout`, `general-purpose`). Launch, background and completion results, the
subagent card, `/agents-live` and the background work list show it, and
`agent_resume`, `agent_retrieve`, `agent_steer` and `agent_cancel` take it as
their only child selector.

An `agent_id` resolves only among the children of the current parent session,
and it stays the same for the child's whole life, including resumes. A different
parent session may independently use the same `agent_id` for its own child.
Tools never look outside the current parent session, and they refuse an
`agent_id` that it has not assigned. Children launched by Hatfield 0.4.3 or older
have no `agent_id` in this version: their cards and history still open, but the
agent tools cannot address them.

New tool results name children by `agent_id`; `agent_retrieve` with
`mode=debug` still returns the internal artifact and run IDs. Handoffs archived
earlier may still mention those older IDs, but they no longer identify a child
in any tool.

Do not use `subagent` to continue an existing child, and do not use `agent_resume` as a fresh-task launcher. A resumed child keeps its existing identity and session history; provide a focused continuation instruction. If a resume cannot start, the call returns the error and the child stays as it was: same final status, still resumable.

Child runs cannot resume or launch other children. Resume is same-parent-session scoped.

## Active-child communication

| Tool | Arguments | Recipient |
|---|---|---|
| `agent_steer` | `text` and the child's `agent_id` | One active direct child in the current parent session |
| `notify_parent` | `text` | The child's runtime-recorded parent; no destination argument |

Both tools accept nonblank UTF-8 text up to 8,192 bytes. They return a persisted
source-submission receipt, not confirmation that the recipient received, read, or
followed the text. There are no subjects, attachments, urgency flags, inbox views,
or tracked question/reply operations.

Use `agent_steer` to amend a running subagent's task or provide new facts.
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
approval policy still apply.

Communication uses ordinary tool workers. If all eligible workers are occupied,
submission waits; messaging has no reserved worker or preemption. Backgrounding a
child wait does not create more execution capacity.

## `agent_cancel`

Use `agent_cancel` to stop a running subagent, including one that was
resumed. Only the main agent can use it, with a child's `agent_id` from its
current session.

`cancellation_requested` means the native request was submitted, not that the
child has already stopped. Cancellation is cooperative; the child may finish
before the request is applied. Check the normal completion or `agent_retrieve`
for the actual outcome. Background a foreground child wait first if the main
agent needs to run independently and issue the cancellation.

## `agent_resume`

Parent-scoped continuation of an existing terminal child run via `follow_up` on the same child `run_id`.

| Argument | Meaning |
|---|---|
| `agent_id` | Required child `agent_id` |
| `task` | Required continuation instruction |
| `backgrounded` | Optional boolean, default `false`. `true` returns on acceptance and the result arrives on completion. |

- Eligible statuses: `completed`, `failed`, `cancelled` when the child run/session is still usable.
- Rejects in-flight artifacts (`running`). The same parent keeps its own children eligible after `/resume`: a child left without an operational row by the reattach is continued on its durable terminal record only when the earlier lifetime is positively known and that record matches the child's canonical tail, otherwise the resume fails closed. Foreign-session and otherwise ineligible targets fail with actionable errors.
- A continuation started after `/resume` belongs to the current parent lifetime: `agent_cancel`, `agent_steer` and `notify_parent` apply to it while it runs, and nothing is dispatched until that binding succeeded. Children of earlier lifetimes that were not continued keep their earlier binding, so those controls still refuse them.
- Refuses oversized children when latest input tokens are near context limit (`min(75% contextWindow, 200k)`; 200k when window unknown).
- Each call resumes one child and returns its full handoff inline. Submit independent calls together for concurrent execution. Responses over 50,000 characters return a notice and the child's `agent_id` instead.
- The child keeps its `agent_id`; each finalize appends an immutable handoff under `handoffs/<uuid>.md`.

## `agent_retrieve`

Parent-scoped retrieval for child artifacts:

| Argument | Meaning |
|---|---|
| `agent_id` | Required child `agent_id` (for example `otter-4821`) |
| `mode` | `handoff` (default), `metadata`, `events`, `history`, `handoff_history`, `debug` |
| `handoff_id` | Optional handoff uuid for `mode=handoff_history` |
| `limit` | Max rows for events/history (default 20, max 100) |

The `agent_id` resolves only in the current parent session; one it has not assigned is refused. Use when a handoff was omitted, a child failed/cancelled/timed out, or you need extra detail — not to re-fetch a successful handoff already returned inline.

`mode=handoff` returns the latest handoff. `mode=handoff_history` lists prior handoffs by default; pass `handoff_id=<uuid>` to fetch one body.

Retrieval results are native structured maps with identity, status, and
mode-specific fields; the model reads the same map as TOON text. `mode=metadata` describes the latest call
that launched or resumed the child. When no handoff
is available yet for a pending or running child, the text reminds the model that
background results arrive automatically. History contains
bounded message records, not Markdown rows to parse. `mode=debug` adds the
internal artifact, child run and parent run IDs; its paths remain relative and
parent-scoped.

Direct `subagent` and `agent_resume` responses give the model a text summary and
carry `structuredContent` with `agent_id`, `status`, `handoff`, and
`handoff_omitted`. Background acceptance tells the model the child moved to the
background and returns `agent_id` and `status: backgrounded`, with an explanatory message, not a terminal handoff. For an omitted handoff, use
the returned `mode: handoff_history` and `handoff_id` with `agent_retrieve` to
retrieve the original archived body, even after a later resume; the TUI shows retrieval guidance instead
of retaining a hidden body. Inline handoffs support Ctrl+O expansion.

`agent_steer` and `notify_parent` confirm that the message was queued at the
source (`submission_id`, `status: source_accepted`), not that the recipient saw
or acted on it. Do not resend a message just to check.

## Subagent live view (parent TUI)

- `/agents-live` — picker of known child runs; Enter opens interactive live view for steering / child HITL.
- `/agents-main` (and `Ctrl+\` toggle) — return to the main agent.
- Transcript cards surface live child progress and remind about `/agents-live`.
- Live view is a dedicated navigation mode: only `/agents-main`, `/main` and `/agents-live` run there. Other slash commands and `!` shell commands require returning to main first.

## Related

- Human questions in children: [human-input.md](human-input.md)
- Approvals: [approvals.md](approvals.md)
- MCP tool availability: [mcp.md](mcp.md)
