# Scheduling

[Architecture](README.md) · [Recurring-work usage](../docs/background-processes.md)

The optional built-in `SchedulingExtension` registers the main-only `schedule`
tool (`create`, `list`, `cancel`; target `bash`), the `/schedule`
picker, a session-start hook, the `scheduling` recurring source and the
`scheduling.execute` extension-job handler. It is not in the default
`extensions.enabled` list; no Composer package is needed.

```mermaid
flowchart TB
    Tool["schedule create / cancel"] --> Store["SessionScheduleRepository: filesystem cache + lock"]
    Start["onAfterSessionStart"] -->|"New controller ID, clear definitions"| Store
    Scheduler["Symfony Scheduler: scheduler_default consumer"] -->|"RefreshExtensionRecurringJobs every 1 s"| Registry["ExtensionRecurringJobRegistry::refresh()"]
    Store -->|"jobs(runId)"| Registry
    Registry -->|"Add, replace or remove RecurringMessage"| Scheduler
    Registry -->|"First eligible run: dispatch now"| Queue[("tool queue")]
    Scheduler -->|"Later runs: RedispatchMessage to tool"| Queue
    Queue --> Job["ExtensionAgentJobWorker: scheduling.execute"]
    Job -->|"Exists, same controller ID, not expired"| Invoke["ExtensionToolInvoker: noninteractive bash"]
    Invoke --> Notice["notifyOwner: result to owning session"]
```

Definitions live in a filesystem cache under `.hatfield/cache`, written under a
Symfony lock and filtered by the current controller identity. They are not a
durable restoration contract: the session-start hook issues a new controller ID
and clears them.

The registry refreshes every second. A job enters the schedule only once it is
eligible; Symfony starts new triggers strictly after first observation, so the
registry dispatches the first execution itself with `TransportNamesStamp('tool')`.
Subsequent occurrences use `RecurringMessage::every()` semantics. Optional
lifetime (`for_seconds`) bounds future dispatch. Cancellation removes the
definition; the next refresh removes its trigger. It does not stop an invocation
already running. Job execution rechecks that its definition still exists, belongs
to the same controller and has not expired.

Scheduled tool invocation is noninteractive: the tool context disallows human
input, so approval-required calls are auto-denied and nothing can wait for a human
answer. A scheduled invocation cannot detach (`backgrounded: true` fails
validation). Notifications use the existing owner-message flow; no polling loop or
extra coordinator is required. Recurring occurrences explicitly redispatch to
`tool`, reusing the extension-job handler. Ordinary extension-agent dispatch
instead uses `extension_agent`.

## Other clocks are separate

- File-completion index refresh (`FileMentionIndexBuilder::refreshScheduled()`,
  every minute) and the session resource sampler are built-in tasks on the
  same `default` schedule, not user `schedule` definitions. Every open controller
  runs that schedule. Outside Git worktrees the scheduled refresh and TUI
  reader skip the index unless `file_mentions.index_non_git` is enabled.
  In eligible directories a scheduled refresh skips its scan when another
  scheduler published the same index less than five seconds earlier. Otherwise
  it compares the generated JSONL with the published file as it scans. Identical
  bytes leave the index and its modification time untouched. Changes are published
  by atomic rename. `completion:file-index:refresh` always rebuilds. The background-process
  cleanup, recovery and sidecar-lock prune tasks (every 300 seconds) and temporary
  session cleanup (every 1800 seconds) use the same schedule; see
  [backgrounding](backgrounding.md).
- Deferred child-batch deadlines use **durable `run_control` messages with
  `DelayStamp`**, not the in-memory recurring schedule.
- Bash timeouts belong to their invocation; recurring cancellation does not
  replace those execution deadlines.

Sources: [SchedulingExtension](../src/CodingAgent/Extension/Builtin/Scheduling/SchedulingExtension.php),
[schedule repository](../src/CodingAgent/Extension/Builtin/Scheduling/SessionScheduleRepository.php),
[recurring registry](../src/CodingAgent/Extension/ExtensionRecurringJobRegistry.php),
[ExtensionToolInvoker](../src/CodingAgent/Extension/ExtensionToolInvoker.php).
