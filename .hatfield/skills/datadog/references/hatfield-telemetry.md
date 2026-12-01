# Hatfield telemetry

Use these known identifiers and queries instead of rediscovering the Hatfield service. Re-run discovery only when a query stops returning data or the user asks for broader coverage.

Status (2026-09-05): the ddtrace PHP extension was retired, so Hatfield emits no APM
spans, no `trace.*` metrics, and no `dd.trace_id` log correlation. Logs and Process
Check metrics continue. Log-based replacements live in
[`docs/datadog.md`](../../../../docs/datadog.md).

## Known identifiers

| Item | Value |
|---|---|
| Service | `hatfield` |
| Known environment | `dev` |
| Log source | `php` |

## Confirmed log signals

Use `service:hatfield env:dev` for Hatfield dev logs. The dashboard's `$env`
variable expands to `env:<value>`; use an explicit environment outside the dashboard.

- Warnings and errors: `service:hatfield env:dev source:php status:(warn OR error OR critical OR alert OR emergency)`.
- Tool failures: `service:hatfield env:dev status:warn "Failed to execute tool"`.
- Completed LLM and tool calls: `service:hatfield env:dev message:"agent_loop.trace.finish"`, with `@context.span_name:llm.call` or `@context.span_name:tool.call`. These are log events, not APM spans. Filter to finish events so start and finish records do not double counts.

Aggregate counts and correlate timestamps, service, environment, and known changes. Do not assume `run_id`, `session_id`, `component`, `event_type`, tool name, provider, or model are indexed facets. Verify fields before filtering or grouping; timing alone does not prove causation.

## Unsupported signals

### Cache hit rate

A seven-day search found no Hatfield provider, prompt, response, or llama cache hit and miss telemetry. Cache-related metrics that did appear measured code spans or Datadog Trace Agent internals, not a Hatfield cache numerator and denominator.

To support a cache hit-rate widget, emit a counter such as `hatfield.cache.requests` with these tags:

- `cache:provider`, `cache:prompt`, or `cache:response`
- `result:hit` or `result:miss`
- `env`
- optional `provider` or `model`

Calculate the percentage from hits divided by hits plus misses. Name the cache in the widget title. Do not combine unrelated caches into one rate.

### Session storage

No metric measures `.hatfield` or session-directory size. Whole-filesystem metrics are not a substitute.

To support a storage widget, publish a directory-specific gauge such as `hatfield.session_storage.bytes{env:<env>}`. The collector must measure the configured session directory and document whether it includes sessions, logs, cache, or all `.hatfield` data.

### Process CPU, memory, and I/O

The installed Datadog Process Check attaches `service:hatfield`, `env:dev`, and `app:hatfield` to matching Hatfield CLI, controller, and Messenger worker processes.

Current verification proved attributable CPU and RSS series:

```text
sum:system.processes.cpu.pct{service:hatfield,env:dev} by {service,env}
sum:system.processes.mem.rss{service:hatfield,env:dev} by {service,env}
```

Metric types and units:

- `system.processes.cpu.pct`: gauge, percent. Aggregate process CPU may exceed 100% across cores.
- `system.processes.mem.rss`: gauge, bytes.
- `system.processes.ioread_bytes`: gauge, bytes.
- `system.processes.iowrite_bytes`: gauge, bytes.
- `system.processes.ioread_bytes_count`: count, bytes.
- `system.processes.iowrite_bytes_count`: count, bytes.

No read or write I/O variant returned a current `service:hatfield`, `env:dev` series. Do not add an I/O widget until a read/write pair has live attributable data. If the count variants begin reporting, use `.as_rate()` to display bytes per second. Do not substitute host or device I/O.

### Other gaps

- No queue-depth or oldest-message metric exists.
- No confirmed run-level signal measures end-to-end run duration and outcome.
- Disk and network metrics have only shared-host scope.

## Discovery tools

Use these tools when current data needs confirmation:

Discover the smallest read-only capability for service context, metric metadata, metric time series, or log aggregation using [MCP guidance](mcp.md). Use aggregate counts in place of raw log bodies where possible; load any server-provided guide required by the selected tool before calling it.

Read-back of a dashboard proves its definitions, not rendered values. Execute each final widget, then prove current data with the corresponding log or metric tool.
