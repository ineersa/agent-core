---
builtin: true
description: Background Bash, PHP scripts and child calls; inspect or stop work; enable and use recurring schedules.
---

# Background and recurring work

## Start background work

Direct `bash`, `code_mode`, `subagent` and `agent_resume` calls accept
`backgrounded: true`. Default `false` waits for their result. Background launch
returns an acknowledgement after startup; fast completion can win that race.
There is no `bg_start` tool.

You can also press **Ctrl+B** while eligible foreground work runs. Select a call
if several are eligible; Enter/Ctrl+B confirms and Escape cancels. In child live
view it targets the child's work. Dialogs retain their handling; without eligible
work Ctrl+B keeps its cursor-left behavior.

Completion arrives automatically. Continue independent work, or end the turn;
do not sleep or poll just to wait. Inspect output only for a concrete decision,
diagnosis or requested progress check. For Bash and code mode, acceptance (including Ctrl+B) ends the foreground default
and inherited launch budget. Only an explicitly supplied timeout continues,
measured from the original launch. Without one there is no wall deadline after
acceptance. Stop controls and session shutdown still apply.
A code mode script can start background Bash with
`bash($command, backgrounded: true)`; use it instead of `nohup` or `&`.
The job belongs to the session, not the script: it keeps running after the
script returns, is cancelled or times out, and is listed, stopped and reported
like a direct background call. Scheduled scripts cannot start background Bash,
and a script cannot background another script.

## Inspect and stop

| Interface | Scope |
|---|---|
| `/bg` | Main-view picker for accepted Bash jobs and background PHP scripts, including owned children |
| `bg_status list` | Accepted Bash jobs for the calling session only; background scripts are not listed |
| `bg_status log` with `pid` | Bounded Bash log tail and retained-log reference |
| `bg_status stop` with `pid` | Stop that accepted Bash process group |
| `/agents-live` or Ctrl+backslash | Child status/live view; agents are not `/bg` entries |

Bash retains at most **100 MiB** of combined stdout and stderr per command.
When output exceeds the retention budget, the log keeps the beginning and the
latest tail and reports how many bytes were discarded. Hatfield continues
reading the command's output; reaching the limit does not stop the command.
Near-limit logs are referenced directly when the session owns the log. Nested
commands save a bounded attachment before their temporary log is removed.

`/bg` asks for confirmation, default No, then requests stop without blocking the
terminal through termination grace. Its list is a snapshot: reopen to refresh.
An unavailable record/reply is an unknown outcome, not confirmed termination or
permission to signal a guessed PID. Stops still deliver normal completion notices.

Active work appears below the editor; children needing input are marked without
stealing focus. Completed work leaves this active area; artifacts remain available
through `agent_retrieve`.

### Ownership and recovery limits

- Bash detaches the same process, never launches a second copy. Only explicitly accepted jobs are visible to `bg_status`.
- Accepted Bash survives worker recycling, not controller shutdown/restart.
  Shutdown stops owned jobs but retains native evidence for unresolved replay.
  Missing exit status does not mean an external action did not happen.
- Canonical background code mode runs as a session-owned PHP process. It uses
  the session broker for nested calls rather than a socket to the launching
  worker. `/bg` can request stop. Losing PHP still loses its stack; Hatfield
  does not rerun the script. Session shutdown stops the job.
- Background child launch/resume releases the parent's wait; the same child keeps
  its deadline and later supplies a handoff. Retrieve its existing artifact rather
  than launching a duplicate. A child Bash completion can be forwarded to the root
  parent after its owner settles; it does not automatically resume the child.
- Use Hatfield stop controls, not arbitrary signals to host processes.

Background logs use `.hatfield/tmp/bg` under the project CWD, with an internal
five-second graceful-stop period. `tools.background_process.log_tail_chars`
remains configurable (default `5000`). See [settings](settings.md).

### Finished Bash retention

The scheduler removes Bash records and their exact `.pid`, `.status` and `.log`
files more than **one day after recorded completion**, including jobs belonging
to open sessions. This is fixed internal retention, not a setting. Accepted
background jobs are kept until their completion receipt is consumed; missing,
pending or forwarding receipts keep the job regardless of age.

Each controller's scheduler checks at most 500 eligible records every 300 seconds.
The pass only deletes already-terminal Bash jobs: it never checks PID visibility,
signals processes, refreshes status or stops work. Running jobs, code-mode launch
records, rowless orphan files and unsafe or locked sidecar sets remain untouched.
An in-memory cursor passes skipped records and wraps after the end; repeatedly
restarting controllers before they pass a skipped prefix can delay later cleanup.
An eligible 34,000-job backlog takes about six hours of scheduler uptime to drain.

After retention, raw logs and `/bg`/`bg_status` entries disappear; completed-output
attachment copies, canonical events and child-agent handoffs are not deleted.
If a worker/controller crashes after Bash finishes but before its tool result is
committed, the session still has an unresolved call. Reopening that session only
after retention has removed the native evidence can let repair/redelivery execute
the command again; bounded retention deliberately accepts this replay risk.

Cleanup validates all three exact files, removes the PID file first, then status
and log, and finally the row. A crash partway through keeps the row with incomplete
native identity: replay refuses with an unknown-outcome error, and a later pass
finishes cleanup. Permanent session deletion still removes its finished jobs
without waiting for retention, subject to the same path-safety checks: if the
storage directory cannot be resolved safely, its job evidence is retained.

### Conservative recovery of leftovers

A separate scheduler pass examines at most 500 records (unfinished Bash and
code-mode records share the budget) and 500 direct storage-directory entries
every 300 seconds. Bash recovery requires an exact known filename, a normal
**two-field exit-and-writer status marker**, and every existing sidecar to be
older than one day. It never probes PIDs, signals work,
walks subdirectories or follows symlinks. Unreadable, non-regular or uncertain
evidence is kept. Native launch and recovery use the same project-local sidecar
lock with unchanged canonical keys.

**Restart all sessions when upgrading from v0.0.99 or older; mixed versions are
not supported for native sidecar lock removal.** Exclusive sidecar locks now
remove their file on release. A separate periodic pass prunes old, empty native
lock files in `.hatfield/locks/bash-sidecars` only when it can acquire them
without waiting; busy and uncertain files are retained. The lock filename does
not identify the job, so pruning does not check whether its catalog row or
native evidence still exists.

With this positive writer-drain evidence, a stale Bash row can be marked finished
(preserving a recorded stop cause); ordinary retention then handles it, including
completion-receipt protection. A rowless set is removed only after rechecking
under its nonblocking lock that no record references any of its three paths.
Recovery and retention also keep ambiguous sets when another row mentions the
same native sibling basename, including a differently spelled directory path.
Directory position and the row cursor are in-memory progress hints, not ownership
proof; restarts and directory changes can delay reclamation. If orphan removal
loses its status marker in a crash, a surviving log/PID fragment stays untouched.

### Finished code-mode retention

Maintenance silently classifies foreground code-mode jobs as finished when the
native wrapper records a normal exit of the immediate PHP process, even if the
evidence is young. It leaves background notification state to the owner and does
not inspect or signal PIDs.
Only a canonical decimal exit code from 0 through 127 followed by a newline
qualifies; missing, malformed, synthetic and signal-range markers do not.

The exact native PID, status and log files and their catalog entry are eligible
for removal once the status file's modification time is more than seven days old.
A deferred call must be completed, with a consumed receipt if it was backgrounded.
A standalone invocation instead needs a recorded retirement fence; contradictory
standalone and deferred metadata is retained. A rowless set can qualify
without deferred metadata, but only if no catalog entry references any sibling.
Workspaces, replies, deferred metadata, receipts, attachments and canonical
results are not removed by this maintenance. Workspace cleanup normally belongs
to the session owner. After the catalog entry is removed, leftover temporary
workspaces depend on the host’s temporary-file policy, which varies by platform
and can defer cleanup based on activity.

A read-only measurement on 4 December 2026 found 36 `/tmp/hcm*` workspaces
(about 468 MiB logical size), all still cataloged and none eligible for retirement
that day. That host runs temporary-file cleanup daily with a 30-day age policy;
this is a fallback, not a seven-day workspace-removal guarantee.

A detached descendant can keep inherited output open after PHP exits. Its log
writes do not restart the seven-day clock, and late output may be lost after
removal. Ambiguous paths and log/PID-only fragments can remain indefinitely.

## Recurring work: `schedule`

Enable the optional built-in extension with the Extensions tab in `hatfield setup`: select
**Scheduling (built in)**, enable for the parent, save and restart Hatfield.
No Composer package is needed. If `schedule` is absent from the current tool
catalog, explain this prerequisite; do not assume availability or change settings
without user approval.

Example tool arguments:

```json
{"action":"create","tool":"bash","arguments":{"command":"git status --short"},"every":"5 minutes","for_seconds":3600}
```

Use `action: list` to inspect definitions and `action: cancel` with the returned
`id` to cancel one. `/schedule` provides the terminal list/cancellation picker.
Intervals accept forms such as `30 seconds`, `5 minutes` or `PT1H`.
`code_mode` is also a target when enabled; pass its ordinary `script` arguments.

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
