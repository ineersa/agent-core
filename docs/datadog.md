# Datadog setup for local Hatfield development

Optional local log and process observability for maintainers. Not model-visible.

Hatfield does not use the ddtrace PHP extension. Its
`datadog-ipc-helper` processes exhausted host memory and CPU
([dd-trace-php#4042](https://github.com/DataDog/dd-trace-php/issues/4042)). Keep the
extension disabled. The application emits no APM spans, no `trace.*` metrics, no
profiling data, and no log trace correlation. Observability comes from structured
JSONL logs, the Datadog Agent's file collection and Process Check, and log-derived
metrics defined in Datadog. `castor run:agent` also opts in to session resource gauges.

## Principles

- Structured event-style log messages with correlation fields (`run_id`, `session_id`, `component`, `event_type`).
- Normal events omit raw prompts and tool output. The bounded error-only captures in [Provider failure diagnostics](#provider-failure-diagnostics) are explicit exceptions. Never capture full session history, env secrets, or API keys.
- Application work never depends on Datadog. Normal launches run no Datadog transport or buffer. The opt-in Castor sampler sends best-effort UDP without a client package.

### Terminal input loss

Search for `context.event_type:tui.stdin.closed` or look for `tui.stdin.closed`
in the affected project's `.hatfield/logs/agent-*.log` (default path). The TUI
logs one ERROR when Symfony removes its stdin watcher after EOF or a failed
read. `error` preserves the PHP read notice when available. PHP may report
`EIO` as an empty read with `eof: true` rather than `fread_returned_false: true`.

Compare `at_mount` with `at_loss`: each records PID, parent PID, process group,
OS session ID and TTY names for standard input, output and error. On Linux,
when procfs is readable, `tty_nr` identifies the controlling terminal, `tpgid`
is its foreground process group, and `SigBlk`, `SigIgn` and `SigCgt` are the
kernel's hexadecimal signal masks. A change from `pgid == tpgid` to a different
positive `tpgid` suggests a job-control change; it does not prove why input
failed. The snapshots exclude keystrokes, prompts, command lines and environment
values. Hatfield does not poll for changes or retry the read.

### Edit lock contention

An edit that cannot acquire its target inode lock within five seconds emits one
ERROR event, `edit.inode_lock_timeout`, before closing its waiting descriptor.
Search by `context.event_type:edit.inode_lock_timeout`, then correlate `run_id`,
`tool_call_id`, `step_id` and `waiter_pid` with other tool/process events.

The event includes target/resolved paths, opened and current-path device/inode
identity (including link count), elapsed wait and acquisition attempts. On Linux,
it also captures matching `/proc/locks` records, original lock PIDs, process start
ticks/parent/state/executable/namespaces, and matching descriptor numbers/flags/mount
IDs for the waiter and visible holders. A 24-frame argument-free call stack shows
the invocation path. File and patch contents, command lines,
environment values and unrelated lock records are never included.

Evidence is a best-effort snapshot, not proof of ownership history. Procfs may be
unavailable, permission/namespace restricted, or change during collection. An
inherited flock can survive its original PID; the reported PID does not enumerate
all inheriting holders. Reads are bounded to 1 MiB of lock records, 16 matches and
256 descriptors per relevant process, with unavailable/truncated markers. There
is no global process scan. An empty match does **not** mean no holder existed.
Preserve these diagnostics and investigate; do not infer a root cause from the
timeout alone or terminate a process based only on a stale PID.

### Process memory samples

`LogContextProcessor` adds sampler fields on every record:

- `sampler_pid`: process that produced the memory sample
- `pid`: current process id unless the call site already set `pid` in `extra` or `context`
- `memory_usage`: live PHP bytes (`memory_get_usage(false)`)
- `memory_allocated`: allocator-reserved bytes (`memory_get_usage(true)`)
- `memory_peak`: peak allocator-reserved bytes
- `memory_limit`: current `memory_limit` ini value

Use `sampler_pid` for heap attribution. Ambient `pid` alone does not override
the process sample; only an explicit call-site `pid` does. Treat `memory_peak`
as a lifetime high-water mark, not a steady-growth signal.

Lifecycle checkpoints use message `process.memory.checkpoint` with
`event_type` values such as `tui.resume.mounted`, `compaction.retention.applied`,
`tui.activity.terminal`, `tui.compaction.settled`, `tui.memory.idle`, and
`tui.session.shutdown`. Those records carry scalar counts only (block/kind/text-byte
totals, seq). Compaction projection checkpoints also include
`retention_floor_block_id`. TUI checkpoints label retained parent transcript
counts with `transcript_scope: parent`, plus `visible_run_id` and `live_child_view`.
Boundary samples use `checkpoint_phase: pre_next_frame`. The one-shot idle sample
uses `checkpoint_phase: next_tick_after_boundary` after a live terminal or
compaction boundary, or `checkpoint_phase: next_tick_after_mount` when a fresh,
idle, or terminal mount never crosses a live boundary before the first stable tick.
They need `logging.level: info`.

TUI terminal and compaction boundary samples come from successfully applied
runtime events in a poll. Marks are per-event before/after activity and
`isCompacting` transitions after a successful apply, coalesced once per poll.
Ignored state-machine events and already-applied retries do not mark. One poll
can emit both `tui.activity.terminal` and `tui.compaction.settled` when both
kinds applied; repeats of the same kind in that poll coalesce to one record
each. A boundary that immediately continues (queued follow-up, still
compacting) still emits the boundary sample and skips the idle sample until
the next stable idle tick. Checkpoint emission is best-effort: logger failures
degrade to a sanitized `error_log` line and must not interrupt mount, tick,
switch, reload, or shutdown.

`tui.activity.terminal` includes `boundary_activity` for the activity value
observed immediately after the successful terminalizing apply (for example
`completed`, `failed`, or `cancelled`). Later queued follow-up dispatch in the
same poll can leave the tick-end `activity` as `starting`; use
`boundary_activity` for the terminal mark. `tui.compaction.settled` covers both
successful compaction completion and compaction failure: settlement is the
`isCompacting` true→false transition, not success alone.

## Castor helpers

```bash
castor datadog:smoke        # Agent status, log path, and collector config diagnostic
castor datadog:log-config   # print ops/datadog/hatfield.d/conf.yaml + install hints
castor datadog:smoke-log    # append one JSONL smoke line under project .hatfield/logs
```

## Agent log collection

1. Enable logs in the Datadog Agent (`logs_enabled: true`).
2. Install the sample config from this repo. Its two `path:` entries are absolute
   globs for one maintainer's main checkout and worktree root. Install a copy whose
   paths match your checkout, worktree layout and any custom log directory.

```bash
castor datadog:log-config
# then follow the printed install steps, e.g.:
sudo mkdir -p /etc/datadog-agent/conf.d/hatfield.d
sudo install -o dd-agent -g dd-agent -m 0644 \
  ops/datadog/hatfield.d/conf.yaml \
  /etc/datadog-agent/conf.d/hatfield.d/conf.yaml
```

3. Ensure the Agent user can traverse to and read Hatfield log files under the active
   log directory (`logging.path` / `HATFIELD_LOG_DIR`, default project `.hatfield/logs/`).
   On Linux this often means ACL execute on parent dirs and read on the log dir
   (`setfacl`). The `setfacl` hints printed by `castor datadog:log-config` use the
   same hard-coded maintainer paths, so replace them with your own directories.
4. Restart the Agent and write a smoke line:

```bash
# Linux (systemd). Adapt for other service managers.
sudo systemctl restart datadog-agent
castor datadog:smoke-log
```

`castor datadog:smoke-log` writes under project `.hatfield/logs/` only. It does
not follow a custom `logging.path` / `HATFIELD_LOG_DIR`. For a non-default log path,
inspect or inject a smoke line in the configured directory manually.

Search Logs Explorer for the printed smoke message. The sample config includes
masking rules for common secret shapes. It collects the main checkout
(`checkout:main`) and worktree logs (`checkout:worktree`), so scope queries when a
result should cover only one checkout.

## Hatfield process metrics

The Datadog Process Check can aggregate CPU, resident memory, and process I/O for
the Hatfield CLI, controller, and Messenger workers. Install the sample config:

```bash
sudo install -o dd-agent -g dd-agent -m 0644 \
  ops/datadog/process.d/conf.yaml \
  /etc/datadog-agent/conf.d/process.d/conf.yaml
sudo systemctl restart datadog-agent
```

The config matches command lines containing `hatfield.phar`, `bin/console agent`
or `bin/console messenger:consume`. An installed `hatfield` executable, whether a
native binary or a PHAR installed under that name, does not match until you add a
search string for its path. It tags the resulting `system.processes.*` metrics with
`service:hatfield`, `env:dev`, and `app:hatfield`.

Check the integration after the Agent has completed one collection interval:

```bash
sudo datadog-agent check process
```

Use these dashboard queries:

```text
sum:system.processes.cpu.pct{service:hatfield AND $env}
sum:system.processes.mem.rss{service:hatfield AND $env}
per_second(sum:system.processes.ioread_bytes_count{service:hatfield AND $env})
per_second(sum:system.processes.iowrite_bytes_count{service:hatfield AND $env})
```

The Process Check must match every Hatfield process that belongs in the total.
Short-lived processes can disappear before collection. Datadog documents
`system.processes.cpu.pct` as inaccurate for processes that live for less than
30 seconds. Linux process I/O availability also depends on Agent access to
`/proc/<pid>/io`; verify both I/O metrics before adding dashboard widgets.

## Application metrics from logs

The dashboard (`xza-j7r-e4s`) uses direct log queries.
Counts, group-bys, ratios, and duration percentiles come from the JSONL logs the
Agent already collects, so the dashboard needs no log-based metric, no application
change, and no new transport. The metric definitions below cover the cases log
widgets cannot: retention beyond the log index, metric monitors, and aggregation
across services. Publish them only when you need one of those.

### Field rules

- Span metrics filter `message:agent_loop.trace.finish` and the canonical span name
  (`tool.call`, `llm.call`). Without the finish filter, each `agent_loop.trace.start`
  record doubles the count. Without the span-name filter, worker and orchestrator
  finish records (`turn.execution.*`, `turn.orchestrator.*`) would more than double
  it again when those spans are visible (they default to DEBUG).
- Tool failures are warning records, not span statuses. `tool.call` spans finish
  `status:ok` even when a tool fails, because the worker converts the exception into a
  model-visible tool result. Symfony AI Toolbox emits
  `Failed to execute tool "<name>".` at warning level, and the ambient log context
  attaches `@extra.tool_name`.
- LLM requests emit a success/failure pair: `llm.request.completed` and
  `llm.request.failed` (with `@context.error_category`). Retries emit
  `llm.request.retrying` with `@context.attempt` and `@context.max_attempts`.
- On the normal path a turn issues exactly one `llm.call` span, so
  `hatfield.llm.turns` counts turns. `llm.request.completed` and
  `llm.request.failed` also appear once per turn, after retries resolve;
  `llm.request.retrying` is the record that counts retry attempts. As a
  cross-check, `requests.completed + requests.failed` should approximately equal
  `hatfield.llm.turns`. The `command.application.turn_start_boundary` span is not the
  turn counter.
- Canonical metric spans (`tool.call`, `llm.call`) and request events
  (`llm.request.completed`, `llm.request.failed`, `llm.request.retrying`) stay at
  INFO, so they need `logging.level: info`. Routine worker, orchestrator, commit,
  and latency-probe spans default to DEBUG. Messenger, HTTP client, and Lock
  INFO records are demoted to DEBUG by
  `FrameworkChannelLevelProcessor`; their warnings and errors stay unchanged.
  The project `.hatfield/settings.yaml` sets `logging.level: info`; the shipped
  default is `warning`. Failure metrics keep working at `warning` level.
- Durations are numeric: `@context.duration_ms` works as a measure.

### Proposed log-based metrics

| Metric | Log query | Group by | Measure |
|---|---|---|---|
| `hatfield.tool.calls` | `service:hatfield env:dev message:agent_loop.trace.finish @context.span_name:tool.call` | `@context.tool_name` | count |
| `hatfield.tool.failures` | `service:hatfield env:dev status:warn "Failed to execute tool"` | `@extra.tool_name` | count |
| `hatfield.llm.requests.completed` | `service:hatfield env:dev @context.event_type:llm.request.completed` | `@context.model` (optional) | count |
| `hatfield.llm.requests.failed` | `service:hatfield env:dev @context.event_type:llm.request.failed` | `@context.error_category` | count |
| `hatfield.llm.requests.retrying` | `service:hatfield env:dev @context.event_type:llm.request.retrying` | `@context.attempt` | count |
| `hatfield.llm.turns` | `service:hatfield env:dev message:agent_loop.trace.finish @context.span_name:llm.call` | none | count |
| `hatfield.llm.duration` | `service:hatfield env:dev @context.event_type:llm.request.completed` | `@context.model` (optional) | distribution of `@context.duration_ms` |
| `hatfield.tool.duration` | `service:hatfield env:dev message:agent_loop.trace.finish @context.span_name:tool.call` | `@context.tool_name` | distribution of `@context.duration_ms` |

`llm.request.completed` carries both `duration_ms` and `model`. `llm.call` span
records also carry `@context.duration_ms` but no model attribute; use them for step
latency when a model breakdown is not needed.

Rates come from widget formulas over these metrics:

```text
# Tool error rate (all tools)
sum:hatfield.tool.failures{service:hatfield AND $env}.as_count()
  / sum:hatfield.tool.calls{service:hatfield AND $env}.as_count()

# Edit tool error rate
sum:hatfield.tool.failures{service:hatfield AND $env AND context.tool_name:edit}.as_count()
  / sum:hatfield.tool.calls{service:hatfield AND $env AND context.tool_name:edit}.as_count()

# LLM error rate (per turn: each turn emits one request outcome record)
sum:hatfield.llm.requests.failed{service:hatfield AND $env}.as_count()
  / (sum:hatfield.llm.requests.completed{service:hatfield AND $env}.as_count()
     + sum:hatfield.llm.requests.failed{service:hatfield AND $env}.as_count())
```

Datadog turns each group-by facet into a metric tag. Confirm the exact tag name in
Metrics Explorer after publication; the leading `@` from the log attribute is not
part of the metric tag in practice for the checked queries.

### Publication

These metrics are optional; the dashboard does not depend on them.
Create each
metric in Datadog under Logs > Configuration > Log-Based Metrics, or with the Logs
Metrics API. Then verify against a narrow window and compare the counts with the
local log file for the same day. Expect small differences from ingestion lag and from
worktree logs that the Agent collects.

### Opt-in Castor session resource gauges

`castor run:agent` enables a once-per-minute session resource sample over the
Agent's DogStatsD UDP listener (`127.0.0.1:8125` by default). The Castor launcher
sets `HATFIELD_SESSION_RESOURCE_SAMPLER=1`, `HATFIELD_TELEMETRY_ENV=dev`,
`HATFIELD_DOGSTATSD_HOST`, and `HATFIELD_DOGSTATSD_PORT`. Direct binary and PHAR
launches do not enable sampling by default. These are developer-launch parameters,
not persistent Hatfield settings. The UDP listener must be reachable from the sandbox.

When enabled, `SessionResourceSamplerSchedule` adds one job to the existing Symfony
`default` schedule. The `scheduler_default` worker aggregates CPU percent, summed
resident memory, proportional and private memory counters when available, and process count for the
owning `HATFIELD_SESSION_ID` process tree. It includes the TUI, controller,
consumers and descendant tools, but not the Castor, shell or tmux ancestors shared
with other work. It sends:

- `hatfield.session.cpu_percent`
- `hatfield.session.rss_bytes`
- `hatfield.session.process_count`
- `hatfield.session.pss_bytes` when every sampled PID has readable `/proc/<pid>/smaps_rollup`
- `hatfield.session.uss_bytes` when every sampled PID has readable `/proc/<pid>/smaps_rollup`

Tags are `service:hatfield`, `env:<HATFIELD_TELEMETRY_ENV>`,
`session_id:<raw owning session ID>`, and `session_key:<project hash>:<session ID>`.
The project hash is SHA-256 of the canonical runtime project cwd from `app.cwd`,
not the application installation directory. Symlink aliases resolve to the same
project; the same session ID in different directories produces different keys.
The colon separator is preserved in metric tags and log fields. Session tags
create custom metric series per project and session. CPU comes from the second
`top` refresh over roughly 0.2 seconds; it is not a minute average.
RSS is summed resident bytes and can double-count shared pages. PSS comes from
bounded Linux `/proc/<pid>/smaps_rollup` reads and proportions shared pages across
users; USS sums only private pages. Do not treat PSS as private-only memory.
The sample log keeps one `session.resource_sample.sent` event and adds
`memory_counter_status` (`ok`, `partial`, or `unavailable`) plus readable and
unreadable counts. Exited, missing, unsupported, and unreadable sampled PIDs share
the unreadable coverage bucket. Totals and DogStatsD gauges for PSS/USS are emitted
only when status is `ok`. Partial or unavailable coverage omits those gauges and
leaves the totals null rather than reporting zero. Unsupported platforms without
readable `/proc` rollups stay unavailable or partial; they never report a false
zero total. Coverage gaps do not emit per-PID warnings.
The minute cadence can miss short-lived tools and short peaks. Failures stay
local: bounded logs without raw command output or environment contents. UDP sends
are non-blocking and do not acknowledge Datadog ingestion.

Process Check remains the host-wide process view. Use the session gauges when you
need per-session CPU/RSS/count from an opted-in Castor launch.

### Session resource dashboard

[The dashboard definition](../ops/datadog/dashboard.yaml) updates the existing
`xza-j7r-e4s` dashboard in place. The `env` selector defaults to `dev`; this is the
telemetry environment, not `APP_ENV`. The `session` selector defaults to all
sessions and filters resource metrics by `session_key` and logs by
`@extra.session_key`. All metric groups and session comparisons use this qualified
key. Raw `session_id` and `run_id` remain unchanged for correlation.

`LogContextProcessor` derives the same key for correlated records, including logs
from launches without the resource sampler. Explicit `extra.session_id` takes
precedence over call-site `context.session_id`; either takes precedence over the
ambient session ID. Records without a usable session ID receive no derived key.

The dashboard shows last-observed totals, CPU/RSS/process-count trends by session,
a session comparison table, and session-filtered LLM outcomes and errors.
Last-observed samples do not prove that processes remain alive. Restart Hatfield
with the updated application and deploy the updated dashboard definition to use
qualified session selection. There is no historical backfill: old samples and
logs without `session_key` are excluded, including when selecting all sessions.
Session choices appear after an updated sampler-enabled launch sends data.

## Retained visibility and intentional loss

Retained:

- All structured application logs in Datadog Logs, including warnings and errors.
- Dashboard widgets that query logs directly: tool and LLM throughput, latency,
  failures, error rates, and retries, plus the log and process widgets.
- The log-derived metrics listed above, if you publish them for longer retention or
  metric monitors.
- Process Check metrics: CPU, RSS, and process I/O for matched Hatfield processes.
- Opt-in Castor session gauges: `hatfield.session.cpu_percent`,
  `hatfield.session.rss_bytes`, and `hatfield.session.process_count` when
  `castor run:agent` enables the sampler, plus `hatfield.session.pss_bytes` and
  `hatfield.session.uss_bytes` when unique-memory coverage is complete.

Intentionally lost with the extension:

- APM traces and trace waterfall, and the `trace.*` metrics derived from them.
- `dd.trace_id` / `dd.span_id` log correlation. Log ingestion continues; the
  trace-linked views and trace-based filters do not.
- Profiling and database statement spans (`PDOStatement.execute`).
- Span-based dashboard widgets are not present. See the [dashboard definition](../ops/datadog/dashboard.yaml)
  and the Datadog skill's `.hatfield/skills/datadog/references/hatfield-dashboard.md`
  for the current widget set.

Verify extension-free operation:

```bash
php -m | grep ddtrace    # expect no output
castor datadog:smoke     # expect: log path readable, collector config present
castor diag:diagnostic
```

## Provider failure diagnostics

The `llm.provider.stream_error` warning includes HTTP status, content type, and
the response request ID when available. For non-JSON HTTP errors, it also includes
`response_body_preview`, capped at 2,048 UTF-8 bytes, and `response_body_truncated`.
The existing diagnostic sanitizer redacts common credential patterns before truncation.
JSON error bodies retain structural metadata only.

Unmapped ChatGPT provider errors retain `response_error_code`,
`response_error_type`, and `response_error_param` even when no raw HTTP response
is available. Stream warnings and final `llm.request.failed` warnings carry these
fields; retry reasons and visible failures include the same identifiers. Each
field is restricted to an ASCII identifier of at most 128 bytes. Invalid fields
are omitted, and provider free-text messages are not copied into these diagnostics.

## Related

- Logging keys: [settings.md](settings.md)
- Runtime privacy notes: root `AGENTS.md`
- Logging architecture: [architecture/logging.md](../architecture/logging.md)
