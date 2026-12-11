---
builtin: true
description: Read when connecting an editor or another ACP client to Hatfield, including starting `hatfield acp`, client configuration, sessions, model options, MCP servers, approvals and limits.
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
command on its error output before it speaks the protocol. A session, new or loaded,
starts from the model and reasoning it is stored with, or from your defaults when
that model is no longer offered; a client can change both for that session (see [Model and reasoning effort](#model-and-reasoning-effort)).

Every session runs with code mode off, whatever `tools.code_mode.enabled` says: the model is
offered the tools directly, with their schemas, and never a `code_mode` tool. `--tools` cannot
bring it back.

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

- The agent does not offer `session/list`, `session/resume`, `session/delete` or `session/set_mode`; the protocol answers them as unsupported. Sessions are resumed with `session/load` only.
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
- The agent also works without a prompt: when background work it started ends, the run continues by
  itself. The client is told once, with a `notice` titled "Background work finished, the agent
  continues by itself" whose text says which work ended, and the turn's updates follow as for any
  turn. A prompt sent meanwhile is accepted: the runtime keeps its message for the next boundary of
  that turn, and the prompt is answered when the turn that takes the message ends. `session/cancel`
  cancels such a turn too, and ends a prompt waiting for it as `cancelled`. One that fails is told
  first with a `notice` carrying the original error, and the session then fails as it does when a
  prompted turn fails. A turn that fails on a question a subagent asked is told the same way, with
  the error of the answer the client gave.
- A client can give a session a system prompt of its own, which is appended to Hatfield's (see
  [Client system prompt](#client-system-prompt)).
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

## Model and reasoning effort

`session/new` and `session/load` answer `configOptions` with two `select` options, as a
client's model picker shows them:

- `model` (category `model`): the value and the name of each choice are `provider/model`,
  the models `/model` offers in the terminal, favorites first. The current value is
  the model the session runs on: its stored model while that is still offered,
  otherwise your default model.
- `effort` (category `thought_level`): the reasoning levels that can be set for the
  session, named as `hatfield` names them (`off`, `minimal`, `low`, `medium`, `high`,
  `xhigh`, `max`). They are the levels the model keeps when `hatfield` clamps a level
  to it: those of the model's thinking level map when it declares one, a level that
  sends no reasoning option to the provider included; every level when it declares
  none; and `off` alone when the model does not run with thinking levels. The current
  value is the level the session runs at, its stored level as that clamp leaves it, so
  the option never shows another one: setting the shown value again changes nothing.

`session/set_config_option` changes one of them for that session and answers the whole
list as it is then, so a client shows what the answer says:

- `model` switches the session to another model. The effort is kept as far as the new model
  supports it, and the effort option lists that model's levels.
- `effort` sets the level. A level the `effort` option does not offer is refused
  with `invalid params` and changes nothing.

The change holds from the next request the session makes to the model: the next step of a
running turn, or its next turn, as `/model` does in the terminal. It is accepted while the
session is new, idle or running a turn, and refused for a session that failed, with its
error, or is still loading. An unknown option or value is refused with `invalid params`
and changes nothing.

Only the session changes. Your default model and reasoning level are not written, and a
session created afterwards does not inherit the change.

## Client system prompt

The agent advertises `sessionCapabilities.systemPrompt: {}`: it takes a system prompt
from the client in append mode alone. `session/new` and `session/load` accept it as
`systemPrompt`, with text blocks:

```json
{
  "mode": "append",
  "content": [{ "type": "text", "text": "Answer in French. Keep it short." }]
}
```

The text is stored with the session and ends the system prompt of the session's main
agent, after Hatfield's own instructions and a blank line. It holds for every turn,
whatever model the session runs on and wherever a front-end rewinds the conversation
to, and it belongs to the session: any front-end that continues the session keeps the
stored text and sends nothing for it, the terminal when it resumes the session included.

- At `session/new`, the text is stored with the new session.
- At `session/load`, a `systemPrompt` replaces the text the session had. A load
  without the field keeps it: a client that sends the prompt once keeps it on every
  later load, and one that sends it on each load can change it. The text is stored
  once the session's runtime owns the session and before it attaches it, so a load
  that is refused there, because another live process owns the session, leaves the
  stored text as it was.
- Text blocks are joined by newlines.

A `systemPrompt` is refused with `invalid params`, before anything is created or
attached, when its mode is anything but `append`, when a block is not a text block,
or when no block has text. The text is client content: it is stored with the session
in the project and is never logged.

## MCP servers

The agent advertises `agentCapabilities.mcpCapabilities` as `http: true` and
`sse: false`: `session/new` and `session/load` accept MCP servers as `mcpServers`,
each declared as an `http` or a `stdio` server.

```json
{
  "mcpServers": [
    { "type": "http", "name": "workspace", "url": "http://127.0.0.1:8765/mcp",
      "headers": [{ "name": "Authorization", "value": "Bearer <token>" }] },
    { "type": "stdio", "name": "notes", "command": "npx", "args": ["-y", "notes-mcp"],
      "env": [{ "name": "NOTES_DIR", "value": "/tmp/notes" }] }
  ]
}
```

A stdio server from a client is a command Hatfield starts on the client's word. Its
`env` variables are set over a default environment (`HOME`, `LOGNAME`, `PATH`,
`SHELL`, `TERM` and `USER`). The variables the client sets are added over that default
environment and win by name.

- The servers belong to that session alone, beside the ones configured for the
  project in the [MCP settings](mcp.md). Another session of the same agent has
  none of them. `session/load` takes them the same way, and a session continued
  without them, by the terminal for example, runs without them. Nothing of them
  is kept: their values are in no settings file, no log and no event of the
  session, and they reach the process that connects them, as every command of a
  session does, on the session's own command queue. Their definitions, `env` and
  headers included, pass through that queue's file: a local file private to the
  user, which may keep deleted bytes until SQLite reuses the space.
- They are connected as configured servers are. Their tools are offered to the
  model once they are discovered, to the session's subagents too, so, like
  Hatfield's own MCP tools, they may be missing from the first request of a new
  session. A server that fails to start is logged with its error and the session
  runs without it. They are connected again when the process that holds them is
  replaced after it ended, so the session keeps their tools without a restart.
- Their tools are declared directly, with their schemas, as for a configured
  `direct` server, for the session and for subagents that inherit them.
  A `session/load` that does not give a server again removes it, and its tools,
  before the session runs a turn.
- A declaration the agent cannot take is refused, and the session is created or
  loaded all the same. The client is told in a `warning` notice, one per server,
  before anything else the session reports: `type: "sse"`, a declaration that is
  no server the agent can read, a definition no configured server could have, a
  name that is a whole number (`"123"`), since servers are kept by name, or the
  name of a server configured for the project, which keeps its own server.
  An `acp` server (MCP over ACP) names no command and no URL, so it is refused as
  no server the agent can read; a declaration that names a `command` is read as
  a stdio server whatever its `type` says.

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
  for `sudo`, ends the same way. The status comes from the decision of the hook, which the runtime
  reports with the result and never from its text; a session recorded before the runtime kept that
  report replays its refused calls as completed. See [approvals](approvals.md).
- An `ask_human` question is asked with an `elicitation/create` form whose single `answer` property
  takes a confirmation (boolean), a choice (string with an enum) or free text (string, at least one
  character). Declining, cancelling or accepting the form with an empty text cancels the question. When
  the client does not advertise form elicitation,
  `ask_human` is hidden from the model for the whole process. See [human input](human-input.md).
- The questions of a turn reach the client one at a time, in the order in which the runtime raised
  them, and each answer is sent before the next one is asked: the runtime takes answers in that
  order only.
- A question raised inside a subagent, an `ask_human` question or a tool approval, is asked the
  same way while the session's run waits for that subagent. The request names the session, and its
  text or title says which subagent asks, as `Subagent scout asks`, unless the question brings its
  own header. The answer goes to the subagent. When the subagent ends before the client answered,
  nothing is sent for its question. When the runtime refuses that answer, the prompt fails with the
  reason of the refusal, as it does for a question of the session itself.

## Limits

- MCP over ACP is not supported: an `acp` server, which names no command and no URL,
  is refused, as is an `sse` server. See [MCP servers](#mcp-servers).
- Hatfield's own MCP tools and those of servers the client gave may be missing from
  the model's first request of a new session: their discovery starts with the first
  prompt and is not ordered before it.
- A prompt is plain text: terminal slash commands have no effect over ACP.
- While a session's controller starts, on a prompt that begins a session, on `session/load`, after
  a controller that crashed and while the runtime of a failed session stops, the agent answers
  nothing else until the controller is up or down.
- A subagent that already waits for a human when a session is loaded is not asked: the runtime
  reports that a subagent waits when it starts waiting and does not report it again. A turn that
  then waits for that subagent waits until the client cancels it.
- A question a subagent raises as its turn is cancelled may be asked once more, first, when that
  subagent is resumed and asks again. The runtime ignores the answer to it, and the turn waits
  until the client cancels it.
- No ACP session publishes the `SessionClosingEvent` extension event when the connection
  closes. A temporary session is deleted without it.

## Acceptance tests

`castor test:acp-live` runs the ACP acceptance scenarios against a live `hatfield acp` process and
the model `llama_cpp/flash`: a real client, the process, its controllers, their consumers and the
model. It is not part of `castor test` or `castor check`, because it needs the model to run and
takes a few minutes.

- Prerequisite: your settings configure the provider `llama_cpp` with the model `flash`, and its
  endpoint is running. The task reads that connection before it enters its isolated environment
  and never writes your settings.
- Before the first scenario the model is asked for one token. When it does not answer, the run
  fails with the URL and the error and no scenario runs. It never passes or skips on an
  unreachable model.
- The scenarios assert what the protocol reports and what the controllers asked the model, never
  what the model answered. A scenario that needs a tool call names the tool and its exact
  arguments in its prompt; when the model does not make that call, the scenario fails and says so.
  Nothing is retried. The message of a failure says what the session reported for that turn: its
  updates, how the turn ended and what the assistant answered.
- The task runs under `pi-bwrap` when the wrapper is available, and its output says whether it
  did.
- The model's answer reaches the controller whole, so the suite does not exercise the timing of
  chunk-by-chunk streaming. The cassette-backed process tests cover that:
  `castor test --filter=Acp`.
- The agent under test is launched from source in the test environment, as the other tests launch
  it (`php bin/console acp`). The suite does not exercise the built PHAR.

A run leaves nothing behind, whether it passes or fails: the connection is written only to a
disposable directory that is removed with the run, and no process of an agent outlives its
scenario. With `HATFIELD_KEEP_TMP=1` the directories of the scenarios are kept under
`var/reports/<run-id>/diagnostics/` for diagnosis; their settings then hold your connection, so
remove them before you share a run.
