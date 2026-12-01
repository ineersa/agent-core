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
| `env` | Extra env for STDIO child | `{}` |
| `cwd` | Working directory for STDIO child; relative paths resolve against the project directory | inherit |
| `url` | HTTP endpoint (implies HTTP transport) | — |
| `headers` | HTTP request headers | `{}` |
| `timeoutMs` | Per-request timeout (ms) | `30000` |
| `startupTimeoutMs` | Startup/connect timeout (ms) | `30000` |
| `availability` | `all` (global inherit) or `specific` (selector-only) | `all` |
| `discovery` | `direct` or `codemode` when code mode is permitted | `direct` |
| `description` | Optional server summary (string or null) | Server-advertised summary or permitted tool names |
| `excludeTools` | Server-side MCP tool names (not Hatfield names) to hide from the registry | `[]` |

Unknown fields are rejected by the config loader. Fields that do not apply to the
derived transport (`args`, `env` or `cwd` on an HTTP server; `headers` on a STDIO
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

- `/mcp` — list configured MCP servers with connection status and discovered Hatfield tool names (from the session `mcp-tools.json` catalog).
- `/mcp reconnect` — drop existing MCP clients for this session, rediscover all configured servers, and rewrite the catalog. Rejected while a run is active; slow servers may still be connecting after the command returns — check `/mcp` again shortly.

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

In a server entry in `.hatfield/mcp.json`, set `"discovery": "codemode"` to omit that server's individual tool declarations when the invoking agent can use `code_mode`. The default is `"direct"`. If code mode is disabled or outside the agent's tool scope, the server's permitted tools are declared directly. This setting does not grant or revoke tool permissions.

The summary prefers a nonblank configured `description`, then a nonblank MCP `serverInfo.description`, then up to ten permitted tool names. Omitted, null, or blank values fall through. If catalog filtering drops tools or the agent has only partial access, neither broad description is shown; the fallback lists only permitted names.

The model receives this server summary, not the tool schemas. The fallback names are examples, not an exhaustive catalog.

Availability is delivered as a durable `<mcp_servers>` context snapshot at startup
when a catalog is already available, or when asynchronous MCP initialization
completes. Resume, `/reload`, and `/mcp reconnect` check for changes at that lifecycle
boundary and append a new snapshot only when needed. The latest snapshot replaces
earlier availability information, including removed servers; it does not grant
permissions. Delivery does not start an extra model turn or interrupt a human wait.

Snapshots are appended at the conversation tail, not inserted into an existing
system prefix. Compaction preserves only the latest host-provided snapshot verbatim
with the other context channels. This minimizes MCP-related prefix changes; it
does not guarantee provider cache reuse or prevent other reload context changes.

Inside code mode, use `searchTools()` and `describeTool()` on permitted MCP tools, then pass the exact runtime name and arguments to `tool()`. See [Code mode](tools.md#code-mode).
