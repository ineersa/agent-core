---
builtin: true
description: Read when configuring, connecting, authorizing or debugging MCP servers, or finding and calling MCP tools.
---

# MCP Client Configuration

Hatfield can call tools exposed by external MCP (Model Context Protocol) servers.

## Configuration files

| Scope | Path |
|---|---|
| User | `~/.hatfield/mcp.json` |
| Project | `<cwd>/.hatfield/mcp.json` |

Both optional. Missing/empty means no MCP servers.

## Merge behavior

Project config overrides user config by **server name** with whole-server replacement (not deep field merge).

Special case: project entry `{ "enabled": false }` disables an inherited server of the same name.

## Schema (JSON)

Each server entry is either **STDIO** (`command`) or **HTTP** (`url`). Transport is **derived** from which field you set — there is no user `transport` field. Do not set both `command` and `url`.

```jsonc
{
  "mcpServers": {
    "local-stdio": {
      "enabled": true,
      "command": "npx",
      "args": ["-y", "some-mcp-server"],
      "env": { "FOO": "bar" },
      "cwd": "/path/to/server",
      "timeoutMs": 30000,
      "startupTimeoutMs": 30000,
      "availability": "all",
      "description": "Search project reference material",
      "excludeTools": []
    },
    "remote-http": {
      "enabled": true,
      "url": "https://example.example/mcp",
      "headers": { "Authorization": "Bearer ..." },
      "timeoutMs": 30000,
      "startupTimeoutMs": 30000,
      "availability": "specific"
    }
  }
}
```

| Field | Meaning | Default |
|---|---|---|
| `enabled` | Include this server | `true` |
| `command` | STDIO executable (implies STDIO transport) | — |
| `args` | STDIO argv list | `[]` |
| `env` | The environment of the STDIO child, replacing Hatfield's own; empty inherits it | `{}` |
| `cwd` | Working directory for STDIO child; relative paths resolve against the project directory | inherit |
| `url` | HTTP endpoint (implies HTTP transport) | — |
| `headers` | HTTP request headers | `{}` |
| `oauth` | HTTP OAuth client and issuer settings; see OAuth below | — |
| `timeoutMs` | Per-request timeout (ms) | `30000` |
| `startupTimeoutMs` | Startup/connect timeout (ms) | `30000` |
| `availability` | `all` (global inherit) or `specific` (selector-only) | `all` |
| `description` | Optional configured server introduction (string or null) | The bare alias in the system prompt's `<mcp_servers>` |
| `excludeTools` | Server-side MCP tool names (not Hatfield names) to hide from the registry | `[]` |

Unknown fields are rejected by the config loader. Fields that do not apply to the
derived transport (`args`, `env` or `cwd` on an HTTP server; `headers` or `oauth` on a STDIO
server) are ignored rather than rejected, as is `discovery`, a removed setting.

`env` and `headers` values may reference environment variables as `${NAME}`. A
referenced variable that is unset or empty fails configuration loading. Use this to
keep tokens out of `mcp.json`; prefer least-privilege env vars and do not commit secrets.

## Availability and child inheritance

Agent frontmatter `tools` entries select MCP tools by runtime name:

| `availability` | Meaning |
|---|---|
| `all` | Server tools participate in **global** MCP inheritance |
| `specific` | Tools are **not** in the global set; only explicit child selectors can add them |

The main agent and children that **omit** `tools` get the global set. This applies
both to CLI discovery and to direct declarations (including ACP). Servers supplied
by an [ACP client](acp.md#mcp-servers) count as global.

An explicit `tools` list grants only what it names. **Upgrading:** if a custom agent
relied on implicit access to global MCP tools, add `mcp:*` to its list. Use a
narrower selector if the agent only needs part of a server.

| Child frontmatter | MCP access |
|---|---|
| `tools: []` | None; no ordinary tools either |
| `tools: [bash]` | None |
| `tools: [bash, "mcp:*"]` | Global servers only |
| `tools: [bash, "mcp:datadog_*"]` | Matching Datadog tools only, even if other servers are global |
| `tools: [bash, "mcp:*", "mcp:datadog_*"]` | Global tools plus matching Datadog tools |
| `tools: [bash, "mcp:-"]` | None; `mcp:-` overrides all other MCP selectors |

Specific selector grammar (after the `mcp:` prefix):

- Exact runtime name: `mcp:websearch_query`
- Terminal prefix wildcard only: `mcp:websearch_*` (exactly one trailing `*`)
- Embedded/multiple `*` characters are **not** globs (exact match only)

Raw catalog runtime names listed without the `mcp:` prefix are still treated as MCP-owned for policy (they do not bypass availability). Non-MCP tool names pass through as ordinary allowlist entries.

Child denylist `agents.subagent_excluded_tools` still removes named tools after MCP merge.

## Runtime behavior

- MCP tools are registered into the Hatfield tool registry for the session after servers connect and advertise tools.
- Hatfield tool names are `<server>_<tool>`. Server and tool names are sanitized: characters other than ASCII letters, digits, `_` and `-` become `_`, runs of `_` collapse to one, leading and trailing `_` are trimmed, and an empty result becomes `unknown`. If two servers' tools map to the same name, the later one is skipped with a warning.
- Invocations use the MCP connection for the active run; transient disconnects may reconnect automatically.
- The call deadline is the shorter of the server's `timeoutMs` and the tool execution budget. When the deadline passes or the run is cancelled, Hatfield stops waiting. A connection that is still healthy is kept for the next call; a disconnected one is replaced.
- Cancellation does not guarantee that the remote tool stopped or rolled back its changes. Servers can keep working after Hatfield stops waiting. HTTP cancellation cannot interrupt a request that is already blocked.

## Shutdown

Workers disconnect MCP servers on a best-effort basis when they stop. STDIO child
processes are signaled, but a server that spawns its own process tree can leave some
processes running. Treat MCP servers as untrusted process boundaries.

## Slash commands

- `/mcp` opens the server manager. Use Up/Down to select a server and Enter to see its transport, status, failure detail, and Hatfield tool names. Select **Reconnect** to retry that server. Esc goes back to the server list, then closes it. The manager reads configuration and the current catalog when opened and refreshes them about every 2.5 seconds while open.
- `/mcp reconnect <server>` requests a reconnect for one server; `/mcp reconnect` requests a reconnect for all configured servers. A sent request does not mean discovery has finished. Check current status in `/mcp`. Reconnect is refused during an active run or in a draft session. The consumer checks run status again when it receives the request; a failed targeted reconnect is reported, not retried automatically.

## Operations tips

- Keep server lists small; each server adds process/network surface.
- Prefer project config for repo-specific servers and user config for personal defaults.
- After changing MCP JSON, run `/reload` (or restart Hatfield) so the new configuration is read. Use `/mcp reconnect` to reconnect servers without restarting.
- You cannot run slash commands yourself. Ask the user to run `/mcp reconnect`, `/mcp auth <server>` or `/mcp logout <server>` when one is needed.
- You cannot complete a browser sign-in. For OAuth, ask the user to run `hatfield mcp:auth <server>` in their terminal.

## Find MCP tools

How the model reaches a server's tools depends on the [tool surface](tools.md#tool-surfaces):

| Surface | What the model gets |
|---|---|
| `cli` (the default), with bash | No declared MCP tools: the servers in the system prompt's `<mcp_servers>`, found with `hatfield mcp search <query>` and `hatfield mcp describe <server>` in bash, and called with `hatfield mcp <tool> --<arg> <value> …` |
| `direct` (always in ACP), or a run without bash | Every permitted tool declared directly, with its schema; no `<mcp_servers>` listing |

Servers a client gives through ACP are reached the same way. None of this grants or
revokes tool permissions; server availability and child grants decide which tools a
run has.

On both surfaces, the first model request after starting or loading a session waits
for discovery. The whole wait is bounded by the largest `startupTimeoutMs` among
enabled servers (30 seconds by default and for servers supplied by ACP), measured
from when the session queues discovery. If that limit expires, Hatfield logs a warning and
continues with the tools already discovered. Later requests can use tools that
finish loading afterwards. Cancelling the turn ends the wait. Sessions without
servers, isolated sessions and `--tools=none` do not wait.

The `<mcp_servers>` section of the system prompt comes from `mcp.json` alone, without
waiting for servers to connect. Each permitted server appears as its alias and
configured `description`, or as its bare alias when the description is omitted or
blank. `hatfield mcp servers` shows each server's state: `connected`, `connecting`,
`needs_auth`, or `failed` with the server's own error.

Parent tool filters also apply to the listing. An explicit `--tools` list must permit
an MCP-owned tool for a server to appear. With only `--tools-excluded`, affected MCP
namespaces are omitted conservatively because configuration alone cannot prove
another tool is available. These rules do not change execution permissions or wait
for a catalog.

The section is part of the system prompt. Resume and `/reload` rebuild it through
the normal generated-context refresh, including removed servers. Compaction keeps
it with the system prompt. `/mcp reconnect`
refreshes live tools; use `/reload` to refresh configuration-derived guidance.
Ordinary context-refresh cache behavior applies; no cache-hit guarantee is made.

The listing is not a connection-readiness guarantee or a permission grant.
`hatfield mcp describe <server>` returns scoped metadata and bounded tool summaries;
broad configured descriptions are suppressed there when catalog filtering or
tool-level scope excludes capabilities.

## OAuth for HTTP servers

HTTP servers without an explicit `Authorization` header use OAuth when the
server requires it. Run `hatfield mcp:auth <server>` (or `hatfield mcp auth
<server>`) yourself, in your own terminal, not through the agent, and finish
signing in in your browser. The command prints the URL as well; use `--no-browser` to print
it without opening a browser. The callback listens on
`http://127.0.0.1:8765/callback` by default. Reconnect the server in `/mcp`
after signing in; you do not need to restart the session.

In the terminal UI, use **Authenticate** in the `/mcp` server details (shown when the server reports **Needs authentication**; **Re-authenticate** when credentials exist) or enter `/mcp auth <server>`. **Re-authenticate** and **Clear credentials** are available
when a local credential file exists, even if it only contains a client registration.
`/mcp logout <server>` also clears that file. Clearing runs in the same cancellable
overlay as authentication, including while it waits for the credential lock. Authenticate and clear cannot start
during an active run. Successful operations request a reconnect for that server
when reconnect is allowed; a public endpoint can stay connected after clearing.

The authorization overlay always shows a fallback URL once the provider supplies
one. Hatfield does not retain it in the transcript or session history. A wrapped
URL may remain in native terminal scrollback after a resize while pending;
it is no longer useful after the authorization attempt ends. Press Esc or select
**Cancel authentication** to stop a pending login. Normal exit, reload, and
session switch also stop it. After a forced parent kill there is no owner deadline. Once the browser callback
wait starts, the child has its own interactive timeout. Before that wait, or
during logout, a child blocked on the credential lock can remain until the lock
is released.

`hatfield mcp:auth` refuses unknown or disabled servers, stdio servers, and HTTP servers with a configured `Authorization` header.

`hatfield mcp:auth --machine-output <server>` writes JSON Lines to stdout:
an `{"type":"authorization_url","url":"…"}` event when a browser login is needed,
then `{"type":"result","success":true,"message":"…"}` (or `success:false` with a
sanitized diagnostic on failure). The exit status still indicates success or
failure. `--no-browser` suppresses browser launch, not the URL event. Treat the
URL as transient and do not store or log it. Without `--machine-output`, normal
human output is unchanged. `hatfield mcp:logout --machine-output <server>`
emits just the final `result` event.

The optional `oauth` object accepts `clientId`, `clientSecret`, `issuer`,
`scopes` (a list of strings), and `redirectUri`. If you configure a `clientId`,
you must also set the expected `issuer`. Use `${NAME}` in `clientSecret` to
read it from an environment variable. STDIO servers ignore this object.

Credentials are stored in owner-only files under `~/.hatfield/mcp-auth/`.
Run `hatfield mcp:logout <server>` (or `hatfield mcp logout <server>`) yourself,
in your own terminal, to remove that server's local credentials,
then reconnect. This does not revoke credentials at the provider. The session
header and `/mcp` distinguish **Needs authentication** from a connection
failure. The consumer can refresh tokens but never opens a browser.

## Tool results

Hatfield displays MCP text and embedded text resources directly. Displayed
resource links omit user information, query parameters, and fragments, which can
contain credentials. An MCP tool error retains the server's diagnostic and marks
the call as failed; connection and protocol failures are separate.

Audio and embedded blobs are saved in the session's tool attachments. The result
shows the path, MIME type, and decoded size. Images are also saved, detected from
file bytes, and processed like `view_image` for visual input. Unsupported
images and images that exceed the `tools.image` size or dimension limits remain
available as files without being attached to the model request. Invalid base64
produces a diagnostic for that block instead of a file.

## Related

- Agents / child tools: [agents.md](agents.md)
- Settings overview: [settings.md](settings.md)
