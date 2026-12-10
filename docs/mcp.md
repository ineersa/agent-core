---
builtin: true
description: MCP server configuration, merge rules, tool exposure, and worker shutdown.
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
      "discovery": "direct",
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
| `discovery` | `direct` (generated PHP functions under code mode) or `codemode` (`<mcp_servers>` listing and discovery helpers); see below | `direct` |
| `description` | Optional configured server introduction (string or null) | Alias plus `use describeServer()` in generated context |
| `excludeTools` | Server-side MCP tool names (not Hatfield names) to hide from the registry | `[]` |

Unknown fields are rejected by the config loader. Fields that do not apply to the
derived transport (`args`, `env` or `cwd` on an HTTP server; `headers` or `oauth` on a STDIO
server) are ignored rather than rejected.

`env` and `headers` values may reference environment variables as `${NAME}`. A
referenced variable that is unset or empty fails configuration loading. Use this to
keep tokens out of `mcp.json`; prefer least-privilege env vars and do not commit secrets.

## Availability and child inheritance

`AgentMcpToolsResolver` maps agent frontmatter `tools` entries into MCP runtime names:

| `availability` | Meaning |
|---|---|
| `all` | Server tools participate in **global** MCP inheritance |
| `specific` | Tools are **not** in the global set; only explicit child selectors can add them |

When an agent definition **omits** `tools`, or lists tools **without** any `mcp:` selector, the child inherits the **global** MCP set (`availability: all` servers only).

A server the client of an [ACP](acp.md#mcp-servers) session gave is in that global set: it declares no availability of its own, and its tools reach a child as an `all` server's do.

When the definition includes one or more `mcp:` selectors:

| Selector | Policy |
|---|---|
| `mcp:-` | No MCP tools (`none`) — wins over other selectors |
| only `mcp:*` | All globally available MCP tools (`all`) |
| any other `mcp:…` | `specific` mode: start from global tools, then add matches |

Specific selector grammar (after the `mcp:` prefix):

- Exact runtime name: `mcp:websearch_query`
- Terminal prefix wildcard only: `mcp:websearch_*` (exactly one trailing `*`)
- Embedded/multiple `*` characters are **not** globs (exact match only)

Raw catalog runtime names listed without the `mcp:` prefix are still treated as MCP-owned for policy (they do not bypass availability). Non-MCP tool names pass through as ordinary allowlist entries.

Child denylist `agents.subagent_excluded_tools` still removes named tools after MCP merge.

## Runtime behavior

- MCP tools are registered into the Hatfield tool registry for the session after servers connect and advertise tools.
- Hatfield tool names are `<server>_<tool>`, with characters other than letters, digits, `_` and `-` replaced by `_`. If two servers' tools map to the same name, the later one is skipped with a warning.
- Invocations use the MCP client session for the active run; transient disconnects may reconnect according to client manager policy.
- MCP-backed `ExecuteToolCall` messages route to the dedicated `mcp` transport (one consumer per session). Repository maintainers: see `architecture/processes-and-queues.md`.
- MCP calls use the run's cancellation token. The call deadline is the shorter of
  the server's `timeoutMs` and the tool execution budget. When the SDK observes
  cancellation or deadline expiry, Hatfield stops waiting and keeps a still-connected
  MCP client for the next call. If interruption leaves the SDK disconnected, Hatfield
  evicts that client so the next call reconnects. STDIO sends `notifications/cancelled`
  for the pending request;
  HTTP closes its active response body. For protocol versions through
  `2025-11-25`, HTTP also sends a best-effort `notifications/cancelled` POST,
  which can itself block. From `2026-07-28`, HTTP uses stream closure alone.
  HTTP cancellation is cooperative and
  cannot interrupt blocking requests or body reads. The deadline is not a hard
  HTTP wall-clock limit. Servers can still continue work after the
  client stops waiting, so cancellation does not guarantee that a remote tool
  stopped or rolled back its changes.

## Shutdown

Workers perform **best-effort graceful disconnect** on worker stop (`McpWorkerShutdownSubscriber` / connection manager disconnect). STDIO child processes are signaled on shutdown; some grandchildren may still escape if servers spawn unmanaged trees — treat MCP servers as untrusted process boundaries.

## Slash commands

- `/mcp` opens the server manager. Use Up/Down to select a server and Enter to see its transport, status, failure detail, and Hatfield tool names. Select **Reconnect** to retry that server. Esc goes back to the server list, then closes it. The manager reads configuration and the current catalog when opened and refreshes them about every 2.5 seconds while open.
- `/mcp reconnect <server>` requests a reconnect for one server; `/mcp reconnect` requests a reconnect for all configured servers. A sent request does not mean discovery has finished. Check current status in `/mcp`. Reconnect is refused during an active run, in a draft session, or in in-process mode (which has no MCP consumer). The consumer checks run status again when it receives the request; a failed targeted reconnect is reported, not retried automatically.

## Operations tips

- Keep server lists small; each server adds process/network surface.
- Prefer project config for repo-specific servers and user config for personal defaults.
- After changing MCP JSON, run `/mcp reconnect` (or start a new session / `/reload`) so connections and tool catalogs refresh cleanly.

## Related

- Agents / child tools: [agents.md](agents.md)
- Settings overview: [settings.md](settings.md)

## Argument validation

Dynamic MCP tools use their runtime-provided schemas, and Hatfield forwards their arguments without the built-in DTO validation path.


### Discover MCP tools in code mode

When the invoking agent can use `code_mode`, no MCP tool is declared directly, and
`discovery` decides how scripts find a server's tools:

| Code mode | `discovery` | What the model gets |
|---|---|---|
| On | `direct` | Each permitted tool as a generated PHP function, listed in `<code_mode_functions>`; no provider schema, no `<mcp_servers>` entry |
| On | `codemode` | The server in `<mcp_servers>`, found with `searchTools()`, `describeTool()` and `describeServer()` |
| Off, or outside the agent's tool scope | either | Every permitted tool declared directly, with its schema |

`mcp_tool(name, arguments)` calls any permitted MCP tool in either mode (see
[tools](tools.md#tool-surface)). Servers a client gives through ACP are `direct`.
None of this grants or revokes tool permissions; server availability and child
grants decide which tools a run has.

A generated function is named after the tool's runtime name with every character
other than letters, digits and `_` replaced by `_`, so `docs-search` becomes
`docs_search()`. Its parameters come from the tool's input schema: `string`,
`int`, `float`, `bool` and `array` types, `mixed` for anything else, required
parameters first and optional ones defaulting to `null`. When a schema is not a
plain object, or a property name is not a PHP identifier, the function takes the
whole arguments object instead: `docs_search(array $arguments = [])`. It returns
the MCP result envelope, as `mcp_tool()` does. A tool whose function name is
already taken (by another MCP tool, a helper, a PHP function or another tool) gets
no function; a warning is logged, and `mcp_tool()` still calls it.

Functions exist only once discovery has written the catalog, so a new session's
first request may lack them. The listing of a session is refreshed between turns,
after discovery or `/mcp reconnect` finishes and at the end of each turn, and only
when its functions changed: each such change rewrites `<code_mode_functions>` once,
which costs one prompt-cache miss for the context after it. Subagents keep the
listing built at their launch. Every function is listed in full, so a server with
many tools belongs on `codemode`.

The `<mcp_servers>` generated context lists only `codemode` servers. It comes from
configuration, without waiting for servers to connect. Each permitted server appears as its alias and
configured `description`; omitted, null or blank descriptions produce the alias
plus `use describeServer()`. There is no protocol-description or tool-name fallback
in this initial listing, and no new description length cap.

Parent tool filters also apply to the listing. Excluding `code_mode` removes the
discovery channel; an explicit `--tools` list must permit an MCP-owned tool for a
server to appear. With only `--tools-excluded`, affected MCP namespaces are omitted
conservatively because configuration alone cannot prove another tool is available.
These rules do not change execution permissions or wait for a catalog.

The channel sits alongside skills and agents before the conversation. Resume and
`/reload` replace it through the normal generated-context refresh, including removed
servers. Compaction preserves it with the other prologue messages. `/mcp reconnect`
refreshes live tools; use `/reload` to refresh configuration-derived guidance.
Ordinary context-refresh cache behavior applies; no cache-hit guarantee is made.

The listing is not a connection-readiness guarantee or a permission grant. Discovery
helpers inspect the current permitted catalog. `describeServer()` still returns
scoped metadata and bounded tool summaries; broad configured descriptions are
suppressed there when catalog filtering or tool-level scope excludes capabilities.

Inside code mode, use `searchTools()` and `describeTool()` on permitted MCP tools, then pass the exact runtime name and arguments to `mcp_tool()`. See [Code mode](tools.md#code-mode).

## OAuth for HTTP servers

HTTP servers without an explicit `Authorization` header use OAuth when the
server requires it. Run `hatfield mcp:auth <server>` and finish signing in in
your browser. The command prints the URL as well; use `--no-browser` to print
it without opening a browser. The callback listens on
`http://127.0.0.1:8765/callback` by default. Reconnect the server in `/mcp`
after signing in; you do not need to restart the session.

In the terminal UI, use **Authenticate** in the `/mcp` server details or enter
`/mcp auth <server>`. **Re-authenticate** and **Clear credentials** are available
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
Run `hatfield mcp:logout <server>` to remove that server's local credentials,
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

In [code mode](tools.md#code-mode), `mcp_tool()` returns the full MCP result without
`_meta`, including content blocks, `isError`, and optional `structuredContent`.
Binary blocks reference the saved original file by `path` and decoded size
(`bytes`) instead of carrying inline payloads. Normal output caps still apply
to model-facing results.
