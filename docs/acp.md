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

`hatfield acp` uses your default model unless `--model` is set, so configure a provider
and a default model first (`hatfield setup`, Providers tab; see [installation](installation.md)).
`--model` and `--reasoning` only change what new sessions start with.

| Option | Meaning |
|---|---|
| `--cwd=DIR` | Project directory for sessions and storage (default: the current directory) |
| `--tools=a,b` | Only these tools are visible to the model. `--tools=none`: no tool at all |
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

`--tools=none` starts sessions in which the model sees no tool at all, built-in, MCP and
`ask_human` included, so its requests carry no tool definitions. Use it for a prompt that
needs none, such as a commit message written from a diff: text in the diff then has no tool
to act with. `none` must be given alone: `--tools=none,read` fails the command, as an unknown
tool name does. `--tools-excluded` given beside `--tools=none` changes nothing.

Every session runs on the direct tool surface: the model is offered every tool directly, with
its schema, so the client sees each tool call and asks for each approval, whatever `tools.surface`
says. Bash gets no `hatfield` CLI.
Subagents of a session run on the same surface.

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
- After the response to `session/new` or `session/load`, the agent sends one
  `available_commands_update` listing prompt templates from the user, project and settings sources, with their
  command names and descriptions. A template with `argument-hint` frontmatter also carries that
  input hint. Type `/<template> args` to expand it. No update is sent when there are no templates;
  discovery failures are logged and the session continues without the list. The list is not
  refreshed during the session.
- `session/load` resumes a stored session and replays its conversation before it answers: user and
  assistant messages, thinking, and tool calls with their results. When the runtime fails to attach
  the session, the request is answered with a JSON-RPC error that carries the original message, and
  the session can be loaded again. A session that is open already is
  [replayed](#load-an-open-session), [`session/close`](#close-a-session) ends one, and
  [`session/delete`](#delete-a-session) removes one for good.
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
  [Client system prompt](#client-system-prompt)), or, in an agent started with `--temporary`
  and `--tools=none`, replaces everything Hatfield would send (see
  [Isolated sessions](#isolated-sessions)).
- A failed run answers its prompt with a JSON-RPC error that carries the original error message. The
  runtime of the session stops, and the session refuses further prompts until the client loads the
  session again, on the same connection. A prompt is answered with an error the same way when the
  session's controller restarts during the turn or refuses a command the turn waits for: nothing
  would report how such a turn ends.
- What the runtime reports beside the conversation, such as a retried model request or a protocol
  error, is a `notice` for clients that advertise `session.notices`. Other clients get the same
  text as an agent message.
- When `ai.default_model` is unavailable, a new session that uses the replacement says so in a
  `warning` notice at its first prompt. One with a model from `--model` or the client's picker does not.

Without `--temporary`, sessions created over ACP are ordinary stored sessions: the terminal can
resume them later. A session that was never prompted is removed when the connection closes.

### Load an open session

`session/load` of a session this agent already holds replays the stored conversation and answers
with the current `configOptions`, as any load does. Its runtime is not restarted, and a running turn
is not disturbed. A chat page that reloads can show its chat again this way.

- **Idle:** the whole conversation is replayed.
- **During a turn:** what the turn has stored so far is replayed, a tool call that still runs with the
  status `in_progress`. Then the load is answered and the updates of the turn go on; its
  `session/prompt` is answered as usual. No update comes twice or in the middle of the replay.
  The message that is streaming at that moment is not stored yet: the replay leaves it out, and what
  follows is only the rest of it. A prompt the agent has not taken yet is sent as a
  `user_message_chunk` when it takes it. An update may name a tool call the replay did not hold for the same
  reason. A client that shows the replay as the conversation loads the session again when the turn
  ends, and has all of it.
- A question the client was already asked stays open and is not asked again.
- The session keeps the MCP servers and the system prompt it has. Give the same `mcpServers` and
  either the same `systemPrompt` or none. Others are refused with `invalid params`: close the
  session first, then load it with the new ones.
- A session that is still loading is refused with `invalid params`, and one that another process
  has open with an error.

### Context use

The agent tells how full the context window is with the standard `usage_update`: `used` is the number of
input tokens of the last model answer, and `size` is the context window of the session's model. They are
the numbers of the terminal's footer. No `cost` is sent.

```json
{ "sessionUpdate": "usage_update", "used": 48210, "size": 262144 }
```

- **During a turn:** after each model answer, so several times in a turn with tool calls, and before
  `session/prompt` is answered. It may come before the first update of a tool call of that answer.
- **On `session/load`:** once, as the last update of the replay, before the load is answered.
- **Not sent** when the provider reports no token count or the model has no `context_window`. A client keeps
  the last value it got.
- **After a compaction or a model change** the numbers follow with the next model answer.
- A subagent has a context of its own, which is not reported.

### Close a session

The agent advertises `sessionCapabilities.close: {}`. `session/close` ends a session and frees its
processes and memory, while the agent and its other sessions stay. Each open session that was
prompted or loaded holds several processes, so a client with many chats should close those nobody uses.

- Running work is cancelled as with `session/cancel`: a pending `session/prompt` is answered with
  `cancelled` and an open question to the client is withdrawn. A turn that does not end within 5
  seconds is stopped with its processes.
- The answer comes once the runtime has stopped. The session can then be loaded again at once, by
  this agent or another process. This usually takes about a second, and up to 12 when a turn or an
  MCP server does not stop by itself.
- The stored conversation stays. A session that was never prompted and a
  [temporary session](#temporary-sessions) are deleted, as when the client disconnects.
- Closing a session that is unknown or already closed gets the same empty answer.

### Delete a session

The agent advertises `sessionCapabilities.delete: {}`. `session/delete` permanently removes a stored
session, as deleting it in the terminal's `/resume` does: the conversation, the session directory and
what belongs to it, such as the runs of its subagents. Extensions are told the same way. It cannot be undone.

- A session this agent has open is closed first, as with `session/close`: a pending
  `session/prompt` is answered with `cancelled`. If the close fails, nothing is deleted.
- A session another process has open, the terminal or another agent, is refused with `invalid params`
  and stays as it is.
- Only sessions of the agent's project are found. Session ids are numbers that each project counts for
  itself, so send the request to an agent that runs in the project the session belongs to.
- When files of the session cannot be removed, the request is answered with an error that says why.
  Send it again once the cause is gone: it removes what is left.
- A session that is unknown or already deleted gets the same empty answer. A later `session/load`
  answers that there is no such session.
- With `--temporary` the capability is not advertised and the request is answered as unsupported:
  [those sessions](#temporary-sessions) are deleted when they end.

### Disconnect

A client that disconnects should give the agent up to 10 seconds to exit before it kills it: a session
whose MCP server does not answer takes 5 seconds to stop, and the sessions stop one after the other.

## Model and reasoning effort

`session/new` and `session/load` answer `configOptions` with two `select` options, as a
client's model picker shows them:

- `model` (category `model`): the choices are `provider/model`, the models `/model` offers
  in the terminal, favorites first. The current value is the session's model, or your
  default model when the stored one is no longer offered.
- `effort` (category `thought_level`): the reasoning levels the session's model can use,
  named `off` to `max`. The current value is the level the session runs at.

`session/set_config_option` changes one of them for that session and answers the whole
list as it is then. `model` switches the session to another model and keeps the effort
as far as the new model supports it. `effort` sets the level; a level the list does not
offer is refused with `invalid params`. A change applies from the next model request, as
`/model` does in the terminal. Changes are refused while the session is loading or after
it has failed. Only the session changes: your default model and reasoning level are not
written, and a session created afterwards does not inherit the change.

## Client system prompt

The agent advertises `sessionCapabilities.systemPrompt: {}`: it takes a system prompt
from the client in append mode, and in no other unless it was started for
[isolated sessions](#isolated-sessions). `session/new` and `session/load` accept it as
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
- At `session/load`, a `systemPrompt` replaces the text the session had, unless the
  session is [open](#load-an-open-session) in this agent, which keeps its text. A load
  without the field keeps it: a client that sends the prompt once keeps it on every
  later load, and one that sends it on each load can change it. The text is stored
  once the session's runtime owns the session and before it attaches it, so a load
  that is refused there, because another live process owns the session, leaves the
  stored text as it was.
- Text blocks are joined by newlines.

A `systemPrompt` is refused with `invalid params`, before anything is created or
attached, when its mode is anything but `append` (or `override` where it is offered),
when a block is not a text block, or when no block has text. The text is client
content: it is stored with the session in the project and is never logged.

## Isolated sessions

`hatfield acp --temporary --tools=none` offers a client system prompt in override
mode as well. Its `initialize` response advertises:

```json
{ "mode": { "override": { "_meta": { "hatfield.isolation": { "version": 1 } } } } }
```

A session created by `session/new` with `"mode": "override"` is isolated. For a model
that answers with text, the request its turn makes carries two messages and nothing
else: a system message with the client's text (text blocks joined by newlines) and a
user message with the prompt as the client wrote it. No tool is offered. If a provider
returns a tool call although none was offered, the call is refused and the same model
is asked once more, with its own call and the refusal; no other model receives
anything. Nothing Hatfield adds
to a session reaches the model: not its system prompt, `SYSTEM.md`, `APPEND_SYSTEM.md`,
`AGENTS.md`, skills, agent definitions, MCP servers, prompt templates (a prompt that
starts with `/name` is sent as written), context reminders, compaction, stored memory or
extensions. No extension hook runs for the session, no extension is told of it, and none
can deliver a notification into it or is told when it is deleted. The model and
reasoning effort the client sets for the session are those of the request. Other sessions of the same agent, in append mode
or without a `systemPrompt`, run as they do anywhere.

An isolated session takes one prompt of text blocks. Each of these is refused with
`invalid params` (`-32602`):

- `session/new` with `"mode": "override"` and a non-empty `mcpServers`: an isolated
  session connects no MCP server.
- `session/new` or `session/load` with `"mode": "override"` in an agent started
  without both options; `session/load` refuses it in every agent.
- A prompt block that is not a text block.
- A prompt without text: no block, or text blocks that are all empty. The session is
  not used up, so the client can still send its prompt.
- A second prompt, whether sent while the first runs or after it ended.

The session is temporary: when the client closes it or disconnects, its row, its session directory
and its scratch directory are deleted. Deleted content is removed as any deleted
database row or file is, not overwritten. The client's text, the prompt and the
answer are never logged.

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

A call to a server from a client may take up to 30 seconds. A server with slower tools sets its own
limit in its `_meta`, in milliseconds. It is the `timeoutMs` of a server in
[`mcp.json`](mcp.md#configuration-files), for both kinds of server:

```json
{ "type": "http", "name": "workspace", "url": "http://127.0.0.1:8765/mcp", "headers": [],
  "_meta": { "hatfield.timeoutMs": 600000 } }
```

The limit is part of the declaration: a value that is no positive integer refuses the server, and a
`session/load` of an [open session](#load-an-open-session) must give the same one.

- The servers belong to that session alone, beside the ones configured for the
  project in the [MCP settings](mcp.md). Another session of the same agent has
  none of them. `session/load` takes them the same way, and a session continued
  without them, by the terminal for example, runs without them. Nothing of them
  is kept: their values are in no settings file, no log and no event of the
  session, and they reach the process that connects them, as every command of a
  session does, on the session's own command queue. Their definitions, `env` and
  headers included, pass through that queue's file: a local file private to the
  user, which may keep deleted bytes until SQLite reuses the space.
- Discovery starts on the first prompt of a new session or when a session is
  loaded. The first model request waits for configured and client servers together,
  up to the [MCP startup limit](mcp.md#find-mcp-tools). Cancelling the prompt ends
  the wait. A server that fails to start is logged with its error and the session
  runs without it. They are connected again when the process that holds them is
  replaced after it ended, so the session keeps their tools without a restart.
- Their tools are declared directly, with their schemas, like every MCP tool in an
  ACP session, for the session and for subagents that inherit them.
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
whether or not it was prompted; `session/close` does the same for one session. A session a crash or a kill left behind is
removed by the scheduled cleanup after a day.

While the agent runs with `--temporary`, `session/load` is answered with
`invalid params`: a temporary session is deleted when it ends, as
`--temporary` cannot be combined with `--resume` on `hatfield`. The `initialize`
response says so as well: its `agentCapabilities.loadSession` is `false`.

## Questions and approvals

- A tool approval is asked with `session/request_permission`. Each option is the approval's own
  wording, for example `✅ Allow` or `❌ Deny`, and the chosen one is returned to the agent unchanged.
  Denying or cancelling the request refuses the tool call: it ends with the status `failed` and its
  content is the refusal, with its reason and message. A call that a tool-call hook blocks
  directly ends the same way. The status comes from the decision of the hook, which the runtime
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
- Prompt templates are advertised and expand as `/<template> args`. Skills are not advertised:
  `/skill:<name>` is not expanded over ACP; only the terminal builds the skill context.
  Terminal-only commands such as `/model`, `/usage`, and extension slash commands have no effect
  over ACP and are not advertised.
- While a session's controller starts, on a prompt that begins a session, on `session/load`, after
  a controller that crashed and while the runtime of a failed or closed session stops, the agent answers
  nothing else until the controller is up or down.
- A subagent that already waits for a human when a session is loaded is not asked: the runtime
  reports that a subagent waits when it starts waiting and does not report it again. A turn that
  then waits for that subagent waits until the client cancels it.
- A question a subagent raises as its turn is cancelled may be asked once more, first, when that
  subagent is resumed and asks again. The runtime ignores the answer to it, and the turn waits
  until the client cancels it.
