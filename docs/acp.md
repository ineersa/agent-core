---
builtin: true
description: Run Hatfield as an ACP agent so an editor or another ACP client can drive its sessions.
---

# ACP agent

`hatfield acp` serves Hatfield as an [Agent Client Protocol (ACP)](https://agentclientprotocol.com)
agent on its standard input and output, for editors and other ACP clients. Standard output carries
the protocol alone; logs go to the logger.

## Start

```bash
cd /path/to/your/project
hatfield acp
```

| Option | Meaning |
|---|---|
| `--cwd=DIR` | Project directory for sessions and storage (default: the current directory) |
| `--tools=a,b` | Only these tools are visible to the model |
| `--tools-excluded=a,b` | These tools are hidden from the model |
| `--model=PROVIDER/MODEL` | Model every new session starts with (default: your default model) |
| `--reasoning=LEVEL` | Reasoning level every new session starts with (default: your default level) |
| `--temporary` | Every session is temporary: deleted when the client disconnects, never listed |

`--model` and `--reasoning` take the values `hatfield` takes: the model as
`provider/model`, the level as `off`, `minimal`, `low`, `medium`, `high`, `xhigh`
or `max`, kept as far as the model supports it. An invalid value fails the
command on its error output before it speaks the protocol. A loaded session keeps
the model and reasoning it was started with.

## Configure an editor

An ACP client launches Hatfield with the command `hatfield` and the argument
`acp`, in the directory of the project. In Zed, add it to `settings.json` as a
custom agent and select it in the agent panel:

```json
{
  "agent_servers": {
    "Hatfield": {
      "type": "custom",
      "command": "hatfield",
      "args": ["acp"]
    }
  }
}
```

Other clients take the same command and argument where they register a custom
ACP agent. Use the absolute path of `hatfield` when the client's environment
does not resolve it.

## Sessions and turns

- `session/new` creates a stored session of the project.
- `session/load` resumes a stored session and replays its conversation before it answers: user and
  assistant messages, thinking, and tool calls with their results. When the runtime fails to attach
  the session, the request is answered with a JSON-RPC error that carries the original message, and
  the session can be loaded again.
- Every session runs in the project directory of the agent process. A `session/new` or
  `session/load` for another directory is refused with both directories named.
- `session/prompt` returns when the turn ends: `end_turn` when the run completed, `cancelled` after
  `session/cancel`. A session takes one prompt at a time: a prompt for a session whose turn is running
  or still starting is refused with `invalid params`. A prompt carries text blocks and resource links;
  other block types are refused.
- A failed run answers its prompt with a JSON-RPC error that carries the original error message. The
  runtime of the session stops, and the session refuses further prompts until the client loads the
  session again, on the same connection. A prompt is answered with an error the same way when the
  session's controller restarts during the turn or refuses a command the turn waits for: nothing
  would report how such a turn ends.
- What the runtime reports beside the conversation, such as a retried model request or a protocol
  error, is a `notice` for clients that advertise `session.notices`. Other clients get the same
  text as an agent message.

Without `--temporary`, sessions created over ACP are ordinary stored sessions: the terminal can
resume them later. A session that was never prompted is removed when the connection closes.

## Temporary sessions

`hatfield acp --temporary` makes every session the agent creates a [temporary
session](session-storage.md#temporary-sessions): it never appears in a session
listing and cannot be resumed. When the client disconnects, the agent stops the
runtime of each of its sessions and deletes the session with its directory,
whether or not it was prompted. A session a crash or a kill left behind is
removed by the scheduled cleanup after a day.

While the agent runs with `--temporary`, `session/load` is answered with
`invalid params`: a temporary session is deleted when it ends, as
`--temporary` cannot be combined with `--resume` on `hatfield`. The `initialize`
response says so as well: its `agentCapabilities.loadSession` is `false`.

## Questions and approvals

- A tool approval is asked with `session/request_permission`. Each option is the approval's own
  wording, for example `✅ Allow` or `❌ Deny`, and the chosen one is returned to the agent unchanged.
  Denying or cancelling the request refuses the tool call: it ends with the status `failed` and its
  content is the refusal, with its reason and message. A call that a hook blocks, as SafeGuard does
  for `sudo`, ends the same way. See [approvals](approvals.md).
- An `ask_human` question is asked with an `elicitation/create` form whose single `answer` property
  takes a confirmation (boolean), a choice (string with an enum) or free text (string, at least one
  character). Declining, cancelling or accepting the form with an empty text cancels the question. When
  the client does not advertise form elicitation,
  `ask_human` is hidden from the model for the whole process. See [human input](human-input.md).
- The questions of a turn reach the client one at a time, in the order in which the runtime raised
  them, and each answer is sent before the next one is asked: the runtime takes answers in that
  order only.

## Limits

- Session-scoped MCP servers sent with `session/new` or `session/load` are ignored with a logged
  warning. Configure MCP servers in the [settings](mcp.md) instead.
- A prompt is plain text: terminal slash commands have no effect over ACP.
- While a session's controller starts, on a prompt that begins a session, on `session/load`, after
  a controller that crashed and while the runtime of a failed session stops, the agent answers
  nothing else until the controller is up or down.
- A question asked from inside a subagent is not shown over ACP. The turn then waits until the
  client cancels it.
- No ACP session publishes the `SessionClosingEvent` extension event when the connection
  closes. A temporary session is deleted without it.
