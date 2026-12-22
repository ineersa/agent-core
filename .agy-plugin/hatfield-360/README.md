# Hatfield 360 AGY Plugin

Native Google Antigravity (`agy`) plugin that connects AGY sessions to the
Hatfield 360 desktop app over its local Unix domain sockets:

- **Status & worker observability** (`H360_STATUS_ENDPOINT`, v1 protocol,
  `provider: "agy"`): reports session snapshots, titles, models, `ask_question`
  input waits, `prompt.submitted`, `session.transcript`, and `turn.ended`
  (`completed`, `failed`, `cancelled`). Supports both explicit Hatfield 360
  launches (`H360_STATUS_LAUNCH_ID` / `H360_STATUS_TOKEN`) and Linux
  managed-shell registration (`H360_STATUS_BOOTSTRAP_TOKEN`).
- **Agent mail & worker orchestration** (`H360_MAIL_ENDPOINT`): exposes
  `list_peers`, `message_peer`, `h360_notify`, and (for leads) `start_worker`,
  `resume_worker`, `stop_worker`, `close_worker`, and `read_worker` over the
  `hatfield-360_h360` stdio MCP server. Inbound peer/app mail is queued into a
  launch-scoped private inbox and delivered during active turns via
  `PreInvocation` (`injectSteps`) and `Stop` (`continue`), and while idle via
  `src/wake-daemon.mjs` (launched once via `run_command` with `IsDaemon: true`,
  which receives `ANTIGRAVITY_LS_ADDRESS` and calls `agy agentapi send-message`).

Zero external npm dependencies (requires Node.js 18.14+).

## Install

```sh
agy plugin install https://github.com/ineersa/agent-core/tree/main/.agy-plugin/hatfield-360
```

Or register a local checkout in `~/.gemini/config/plugins.json`.

## Permissions

To allow routine Hatfield 360 peer and worker tools without prompting, add rules
in `~/.gemini/antigravity-cli/settings.json` (or via `/permissions`):

```json
{
  "permissions": {
    "allow": [
      "mcp(hatfield-360_h360/list_peers)",
      "mcp(hatfield-360_h360/message_peer)",
      "mcp(hatfield-360_h360/read_worker)",
      "mcp(hatfield-360_h360/start_worker)",
      "mcp(hatfield-360_h360/resume_worker)",
      "mcp(hatfield-360_h360/stop_worker)",
      "mcp(hatfield-360_h360/close_worker)",
      "mcp(hatfield-360_h360/h360_notify)"
    ]
  }
}
```

For unattended AGY workers started by a lead, configure `agents.agy` in Hatfield
360 Settings with `--mode auto` (or project-scoped permission allow rules),
because AGY has no `PermissionRequest` hook to surface interactive approval
prompts to Hatfield 360.

## Known AGY API Limitations vs Hatfield / Claude Code

- **No `PermissionRequest` or `Elicitation` hook:** interactive tool approval
  prompts cannot be reported as `Needs input`. Only `ask_question` waits are
  reported (`input.requested` / `input.resolved`).
- **No hook for a message sent into a running turn** (`alt+m`, recorded with
  AGY 1.6.2): `prompt.submitted` for it is reported at the next `PreInvocation`
  or `Stop` that shows a new `USER_INPUT` transcript entry, not when it is sent.
  Several sent between two such hooks are reported as the latest one only. A
  message left queued is reported when it starts the next turn.
- **No `SessionEnd` hook:** `worker.capabilities` omits `session.ended`. A new
  `SessionStart` or resumed `PreInvocation` for a different `conversationId`
  advances `sessionEpoch` directly.
- **No `SubagentStart` / `SubagentStop` hook:** active subagent count is queried
  on `Stop` via `ConversationService/ListConversations` when
  `ANTIGRAVITY_LS_ADDRESS` is reachable; otherwise `activeSubagents` is `null`
  (never fabricated as `0`).
- **No `PostToolUse` tool output / failed-tool guarantee:** `PostToolUse` clears
  tracked tool waits when fired, and subsequent `PreInvocation` (`invocationNum
  > 0`) or `Stop` clears any remaining wait if `PostToolUse` did not run.
- **No shell background script inventory:** `backgroundScripts` is reported as
  `null`, while `pendingWork` on `turn.ended` uses AGY's `fullyIdle` boolean
  (and `activeSubagents > 0` when known).
- **No explicit reasoning/effort hook field:** AGY hook payloads do not include
  an explicit reasoning or effort field, and the plugin never parses effort out
  of `modelName`. When Hatfield 360 announces `snapshot.reasoning`, snapshots
  report `reasoning: null` (not reported); without that capability the field is
  omitted.
