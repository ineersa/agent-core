---
builtin: true
description: Read when starting, inspecting or stopping background Bash or child-agent work, or enabling and using recurring schedules.
---

# Background and recurring work

## Start background work

Direct `bash`, `subagent` and `agent_resume` calls accept
`backgrounded: true`. Default `false` waits for their result. Background launch
returns an acknowledgement after startup; fast completion can win that race.
There is no `bg_start` tool.

You can also press **Ctrl+B** while eligible foreground work runs. Select a call
if several are eligible; Enter/Ctrl+B confirms and Escape cancels. In child live
view it targets the child's work. Dialogs retain their handling; without eligible
work Ctrl+B keeps its cursor-left behavior.

Completion arrives automatically. Continue independent work, or end the turn;
do not sleep or poll just to wait. Inspect output only for a concrete decision,
diagnosis or requested progress check. For Bash, acceptance (including Ctrl+B) ends the foreground default
and inherited launch budget. Only an explicitly supplied timeout continues,
measured from the original launch. Without one there is no wall deadline after
acceptance. Stop controls and session shutdown still apply. Use `backgrounded: true`
instead of `nohup` or `&`.

## Inspect and stop

| Interface | Scope |
|---|---|
| `/bg` | Main-view picker for accepted Bash jobs, including those of owned children |
| `bg_status list` | Accepted Bash jobs for the calling session only |
| `bg_status log` with `pid` | Bounded Bash log tail and retained-log reference |
| `bg_status stop` with `pid` | Stop that accepted Bash process group |
| `/agents-live` or Ctrl+backslash | Child status/live view; agents are not `/bg` entries |

`bg_status` with `action: list` returns structured data with a `processes` array
(even when empty) and a hint. Each row contains `pid`, `status`, `started_at`,
`exit_code` (null until known), and `command`. Status is `running`, `stopping`,
`stopped`, `finished`, or `finished (unclean)` (no reliable exit status); a
nonzero exit remains in `exit_code`, not the status.
By default `command` is only the first line, capped at **120 Unicode characters**,
including a trailing `…` whenever content is omitted. Set `verbose: true` to get
the original command plus `pgid` and `log_path`. This affects only listing;
`log` and `stop` are unchanged.

```bash
hatfield tools bg_status --action list | jq '.processes'
hatfield tools bg_status --action list --verbose | jq '.processes[] | {pid, command, pgid, log_path}'
```

Bash retains at most **100 MiB** of combined stdout and stderr per command.
When output exceeds the retention budget, the log keeps the beginning and the
latest tail and reports how many bytes were discarded. Hatfield continues
reading the command's output; reaching the limit does not stop the command.
Near-limit logs are referenced directly when the session owns the log. Nested
commands save a bounded attachment before their temporary log is removed.

The rows below the editor show elapsed time for each active command and agent,
even while the main conversation is idle. In `/bg`, move with ↑/↓ to inspect
the command, owner, PID and local start time. Long commands show both ends.
The picker shows status and elapsed time **as of opening**; reopen to refresh.
Use `/agents-live` for agent start times and durations.

Esc closes `/bg`. Enter asks for confirmation (default No), then requests stop
without blocking the terminal through termination grace. The completion notice
shows the job’s final duration and finish time when available.
An unavailable record/reply is an unknown outcome, not confirmed termination or
permission to signal a guessed PID. Stops still deliver normal completion notices.

Active work appears below the editor; children needing input are marked without
stealing focus. Completed work leaves this active area; artifacts remain available
through `agent_retrieve`.

### Ownership and recovery limits

- Only explicitly accepted Bash jobs are visible to `bg_status`.
- Accepted Bash survives worker recycling, not a controller shutdown or restart. Shutdown stops owned jobs. A missing exit status does not mean an external action did not happen.
- Background child launch/resume releases the parent's wait; the same child keeps
  its deadline and later supplies a handoff. Retrieve its existing artifact rather
  than launching a duplicate. A child Bash completion can be forwarded to the root
  parent after its owner settles; it does not automatically resume the child.
- Use Hatfield stop controls, not arbitrary signals to host processes.

Background logs use `.hatfield/tmp/bg` under the project CWD, with an internal
five-second graceful-stop period. `tools.background_process.log_tail_chars`
remains configurable (default `5000`). See [settings](settings.md).

### Finished work retention

Finished Bash jobs and their native files are removed about one day after
completion. A job whose completion receipt has not been consumed is kept until the
receipt is consumed.
Running work and ambiguous leftovers are kept. Removing a job also removes its
raw logs and `/bg`/`bg_status` entries; completed-output attachments, session
events and child-agent handoffs are not deleted.

## Recurring work: `schedule`

Scheduling is an optional built-in extension, disabled by default. Enable it in the
Extensions tab of `hatfield setup` (select **Scheduling (built in)**, enable it for the
parent and save), or list `Ineersa\CodingAgent\Extension\Builtin\Scheduling\SchedulingExtension`
in `extensions.enabled`. Then run `/reload` or restart Hatfield. No Composer package is
needed; see [extensions](extensions.md#scheduling). If `schedule` is absent from the
current tool catalog, explain this prerequisite; do not assume availability or change
settings without user approval.

Example tool arguments:

```json
{"action":"create","tool":"bash","arguments":{"command":"git status --short"},"every":"5 minutes","for_seconds":3600}
```

Use `action: list` to inspect definitions and `action: cancel` with the returned
`id` to cancel one.

Below the editor, `/schedule` shows the active count and the earliest next run
in local time. Open `/schedule` for a snapshot of the commands and their next
runs. Use ↑/↓ to inspect the highlighted command, interval, expiry and short ID.
**No repeat** means there is no further run before expiry. Reopen to refresh.
Press Enter to confirm cancellation (default **No**). No or Esc returns to the
same row; Esc from the list closes the picker.
`every` takes a human-readable duration such as `5 minutes`, an ISO 8601 duration such as `PT1H`,
or a compact one: a positive integer with `s`, `m` or `h`, such as `30s`, `1m` or `2h`. A compact
duration is stored and reported as the long form it stands for (`2h` is `2 hours`); anything else is
rejected as before.

- First execution is immediately eligible. `next` describes the next recurring
  occurrence, not an initial delay.
- Without `for_seconds`, a definition lasts until cancellation or Hatfield closes.
  Definitions require the live process controller and are not restored on reopen.
- Cancellation/expiry prevents future invocations, not work already running.
- Results arrive automatically. Do not use `backgrounded: true`, sleep or polling.
- Scheduled work is noninteractive: approval-required calls and human questions
  are denied, even if the main session has an approval channel.
- There is no caller card to detach, and scheduled invocations are not stoppable
  `/bg` entries. Use execution timeouts or cancel the owning run.

Related: [tools](tools.md), [agents](agents.md), [approvals](approvals.md).
