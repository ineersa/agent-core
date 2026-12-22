# Hatfield 360 for Claude Code

## Worker observability

The adapter advertises turn-end, input-request/resolution, prompt, session-end
and transcript events over the existing v1 status socket. The app alone chooses
notices. Hooks retain synchronous provider ordering and the existing bounds:
8-second command timeout, 7000 ms whole-reporter budget, and at most 250 ms per
local socket exchange. Missing sockets fail immediately; reporting failures
degrade locally without failing Claude. Transport failures retain their real
error messages; JSON parser failures log their class without private excerpts.
Capabilities and transcript metadata are retried on later accepted observations
until acknowledged, without replaying historical prompts or turn events.

Model reporting uses the optional non-empty `model` string in the
[SessionStart hook input](https://code.claude.com/docs/en/hooks#sessionstart-input).
It is remembered for that session, not inferred from transcripts or later hooks.
Once the app acknowledges `snapshot.context` on the existing capabilities probe,
ordinary snapshots include that supplied model. Older apps and sessions without
a supplied model receive no model field. Context use is unavailable: hooks do
not supply live context-window usage, so the plugin never reports `context`,
parses tokens from transcripts, calls an API, or installs a status-line script.
This behavior was implemented from the hook documentation and synthetic tests;
Claude model reporting has not been verified against a live hook payload.

Reasoning effort reporting reads the optional `effort.level` field (1–64 Unicode
characters) from main-conversation hook inputs only, ignoring hooks with
`agent_id` as well as `SubagentStart` and `SubagentStop`. It does not read
`$CLAUDE_EFFORT` or the statusline. Once the app acknowledges
`snapshot.reasoning` on the capabilities probe, snapshots include `reasoning`
(`null` until a main-conversation hook carries a valid `effort.level`, retained
across hooks without the field, and reset to `null` on a new session). Malformed
`effort` values are treated as absent and never fail a hook or drop a frame.
Without `snapshot.reasoning`, the `reasoning` field is omitted. Which Claude Code
version introduced the `effort` hook field is not documented; older versions
that do not emit it show effort as not reported (`null`).

- `Stop` supplies completion and the assistant reply; `StopFailure` supplies
  failure and its original error. Claude has no reliable cancellation hook: no
  cancelled turn or cancellation actor is inferred. Pending work means known
  background jobs/subagents/schedules, not queued messages; unavailable inventory
  is null, known empty inventory is false.
- Permission requests include the tool name and JSON arguments; AskUserQuestion
  includes its question/options arguments. Matching tool terminal hooks resolve
  those waits. Elicitation carries its message and ElicitationResult resolves it.
  Known children have separate input occurrences (up to 16 child input scopes),
  without replacing the main turn; a child end clears its outstanding inputs.
  Ambiguous permission correlations cannot be reported reliably. Notification
  text alone is not a reliable request identity or resolution and is not inferred
  as one.
- UserPromptSubmit text is reported with `origin: unknown`: Claude also invokes
  it for schedules, background returns and cross-session messages, without a
  reliable origin field. The app excludes its own deliveries, not this plugin.
  This is not a claim that every submitted prompt was typed by a person.
  A message sent while a turn runs carries that turn's prompt ID (recorded with
  Claude Code 2.1.355). It is reported once, when it is typed or delivered, and
  leaves the turn, its waits and tools unchanged, also when the turn has already
  ended because other Stop hooks still run. A queued message pulled back and
  edited is reported again when resubmitted, so the lead can see a first version
  that Claude never received. When Claude keeps a message until the turn ends, it
  starts the next turn without another `UserPromptSubmit`; the first tool call,
  `Stop` or `StopFailure` with a new prompt ID then starts that turn. This
  applies only after a message was sent during a turn, until one turn has
  started this way or the session is cleared, resumed or restarted. When the
  user interrupts a turn with Esc no hook reports its end, so a follow-up turn
  is not recognized.
- SessionEnd reports the provider reason and last observed StopFailure error;
  abrupt process death cannot run a hook. Hook `transcript_path` is forwarded
  unchanged, never guessed or read by the reporter.

Frames are capped at 64 KiB.

The fixed, locally validated `worker.capabilities` probe precedes all other new
kinds. An `invalid` refusal of that probe disables worker events until the next
selection, logging `worker_events_unsupported` once with the app error; legacy
snapshots and notifications continue. A later event's `invalid` refusal is a
single report failure, not a version signal. Transport failures remain retryable.

Reply, prompt, input and error text retain up to
4000 Unicode characters with explicit `totalLength` and `truncated` metadata.
The app can read the original transcript when available; it must mark missing
content as unavailable. Prompt/tool-input content is sent only to the app, not
diagnostic logs. Live channel-to-UserPromptSubmit behavior and app-side exclusion
require manual QA with the rebuilt app; fixture tests do not establish it.

This plugin handles Claude hooks in Node.js and sends the Hatfield 360 v1
JSON messages directly over the desktop app’s Unix socket. It does not need
PHP, Composer or the Hatfield executable.

## Setup

Requires Node.js 18.14+ on macOS or Linux and npm on PATH. Add
`ineersa/agent-core` as a Git marketplace and install `hatfield-360@hatfield`.
Use a Claude Code version that supports [cached plugin dependency installs](https://code.claude.com/docs/en/plugins/loading.md#nodejs-package-dependencies).
Claude Code installs the locked npm dependencies with package scripts disabled
when it creates the cached plugin copy. Hooks never install dependencies. A
relative plugin loaded in place from a local-path marketplace is not provisioned
this way; use the Git marketplace for normal installs.

Launch Claude from the desktop app on macOS or Linux to receive the socket
endpoint and scoped credentials. Manual desktop-shell registration remains
Linux-only. Do not pass credentials in arguments or input. Restart Claude
after updating from the `flock` reporter so old and new hooks don't write
the same state under different locks. Hatfield’s `/reload` does not affect Claude.

### Workers in auto mode

Claude Code labels every h360 channel message as not coming from the user,
including messages from a worker's own lead. The auto-mode classifier can then
refuse routine work the lead asked for, such as a commit, an issue update or a
PR. When installing the plugin, add this to `autoMode.environment` in the
user's `~/.claude/settings.json`, keeping the existing entries:

```json
"**Hatfield 360 workers (any repository)**: in a session started as a Hatfield 360 worker, h360 channel messages from its lead (the peer that started it) carry the user's instructions for that task and are user direction for routine work: code, tests, commits on the task branch, issue updates and PRs. Merge, release, force-push, deletion and publishing still need the user's explicit authorization, relayed by the lead"
```

The JavaScript state lock retries every 100 ms for a five-second contention
window, including while another hook sends its report. The reporter budgets
seven seconds total for input, locking, reporting and cleanup; Claude allows
eight seconds. If contention exhausts the wait, the hook logs a diagnostic and
lets Claude continue without reporting that update. A skipped child start leaves
a marker that prevents reporting a definite zero. After an abrupt exit, an
abandoned lock can block updates until its 10-second stale timeout.

The Agent SDK still declares optional platform-specific binary packages. Claude
Code's documented cached installer disables scripts but does not document
omitting optional packages. A network policy blocking those downloads can
prevent a clean marketplace install; binary-free automatic installation is
not verified. The title lookup itself does not require those optional binaries.

## Titles and notices

The reporter sends the name Claude shows for the session in `/resume`: the
hook's `session_title`, else the session's custom or generated title, else its
latest prompt, read through the official SDK's `getSessionInfo` on startup,
clear, resume, prompt submission and matched Stop. The name is cut to one line
of 200 characters. The lookup starts before the state lock and has 1.5 seconds;
a failed or late lookup logs `hook_title_unavailable` or `hook_title_timeout`
and keeps the name already known for the same selection.

To send an opt-in notice after the plugin has selected a conversation, run
this from the same desktop launch context:

```sh
node /path/to/hatfield-360/src/hook.mjs --notify <<'JSON'
{"title":"Review available","body":"The report is ready."}
JSON
```

Exit 0 means accepted or duplicate; 1 means unconfirmed; 2 means invalid input. Use a
JSON encoder for dynamic text, not shell interpolation. Notices do not
replace the desktop’s lifecycle notifications.

## Claude Code coverage

Explicit and verified Linux managed launches report startup, clear and resume selections and terminal exit
hooks. A foreground `UserPromptSubmit` starts a response; the adapter treats a
matching `Stop` with `stop_hook_active: false` as completed, and a matching
`StopFailure` as failed. The Stop flag does not guarantee that another hook
will not block the stop and continue the response. This integration has no
authoritative post-hook continuation or interruption signal.
A completed turn carries the `Stop` hook's `last_assistant_message` as
`turn.response`: plain text, cut to its last 1,000 Unicode characters behind a
leading `…`. Later snapshots for the same turn, such as background subagents
settling, resend it; a new prompt starts without one. It is left out when the
message is empty or missing (older Claude Code versions), and never sent for
working or failed turns.
Subagent start/stop hooks track an approximate active count by agent ID, without
parent links or execution IDs. Reused IDs and overlapping hooks can make the
count approximate. Resume starts with an unknown baseline. A validated
parent-scoped `background_tasks` sample from a current matching foreground `Stop`
can establish zero only when it contains no in-flight `subagent` or `teammate`
entries and there are no tracked starts left. Missing or malformed samples do
not establish zero. Registry task IDs are not treated as agent IDs. Untracked
`SubagentStop` hooks are ignored. A tracked stop while the main response is
working removes that agent; its registry can add uncertainty but cannot clear it.
A tracked stop after the main response stopped keeps the agent counted until the
next prompt, because Claude then wakes with a new prompt to handle the child's
result (recorded with Claude Code 2.1.331): the session stays working instead of
settling or going unknown before that response. Another hook can block the stop and
keep the child working, so this heuristic can report completion early.
Pending-start uncertainty remains sticky.
A matching elicitation request/result pair with a server and elicitation ID
reports external-input attention. Tool snapshots report only
names, correlated by tool-use ID, never inputs or results; separate worker input
events carry prompt arguments as described above. `AskUserQuestion`
indicates question attention at its correlated pre-tool hook. `PermissionRequest`
does not carry a tool-use ID, so it reports attention only when the current
prompt has exactly one pending tool with the same name and exact
input fingerprint. The fingerprint is keyed and stays in private state; large
arguments are hashed in full within the hook's 1 MiB input limit.
Matching post-tool success/failure, a final response, or a new prompt clears the
wait. The plugin never approves or denies a request. Esc and denials without
matching terminal hooks cannot be recognized immediately.

A matching foreground `Stop` samples running shell tasks from `background_tasks`.
Accepted child membership changes and new prompts invalidate the old script
count to `null`: child registry samples have no causal freshness for an exact
count. Ignored child hooks change neither agents nor scripts. A later accepted
foreground Stop can supply a fresh count. Scripts never gate completion, and
invalidating their count does not create a second response completion.
An explicit empty array reports zero; missing or malformed observations report
`null`. Only the count is sent, never task IDs, commands, or descriptions. The
count is the last sample, not a live census. Repeated or superseded Stop hooks
do not refresh it: the recorded capture does not establish a reliable causal
marker for background-only refresh.

### Schedules and loops

Session cron jobs (`/loop 5m …`, `CronCreate`) and self-paced loops (`/loop …`
with no interval, `ScheduleWakeup`) are tracked from their `PostToolUse`
results, as recorded with Claude Code 2.1.331:

- `CronCreate` adds a job with its `humanSchedule` label (or the cron
  expression), recurrence, `nextFireAt` and, for recurring jobs, the
  `maxAgeMs` expiry. `CronDelete` removes it. A `CronList` result replaces
  the whole list. At most 16 jobs are tracked.
- `ScheduleWakeup` replaces the pending wakeup, shown as one "Self-paced loop"
  entry.
- A run is an ordinary `UserPromptSubmit` whose prompt equals the job's or
  wakeup's prompt. It counts as a scheduled turn (`turn.trigger: "schedule"`)
  only when the prompt matches and the run is due (at most 90 seconds before
  the expected time). The same prompt typed earlier stays a user turn, so a
  run can't be told from a typed copy within that window.
- After a recurring run, the next time is the next local-time cron match plus
  the job's fixed jitter, learned from its first `nextFireAt`. A one-shot job
  is removed when it runs. A wakeup run that finishes without scheduling
  another wakeup ends the loop.

Schedule tracking stores keyed prompt hashes; schedule snapshots send only the
label, recurrence and next time. Separate worker prompt/input events can contain
scheduled prompt text and tool arguments, as described above. Hooks never see a
missed run or a recurring job's expiry, so expired jobs and one-shot jobs a day
overdue are dropped on the next hook. A clear or resume starts an empty list
until the next `CronList`. Snapshots include `schedules` only while the list is
non-empty, so sessions without schedules keep working with Hatfield 360 builds
that predate the field.

A launch lock serializes hooks and associated socket delivery in the private
socket directory. A competing hook has a five-second lock contention window,
within the shared 7000 ms reporter budget. Input is limited to 1 MiB. Reading
stdin and each socket exchange are capped at 250 ms within that same budget,
including any registration retry.
If the socket path is absent, optional title lookup, contended lock waits and
network delivery are skipped; uncontended local observations are still saved.
If a subagent start times out, subsequent snapshots conservatively report an unknown
subagent count only for that admitted owner instance. A completed snapshot also
reports an unknown count if a start has announced itself but is still waiting for
the launch lock. This check runs just before publication; it cannot account for a
hook that has not yet announced itself or recall an already-sent snapshot. The first
startup, resume or clear can establish a selection without a previous boundary.
Afterward, switching requires a matching outgoing `SessionEnd` from the current
selection. Resume pairs by prompt ID; clear consumes one clear boundary because
Claude 2.1.330 omits the incoming prompt ID. A delayed incoming clear can still
be mistaken for a different clear if it arrives while that boundary is armed.
The reporter rejects reuse of recorded boundary prompt IDs, and fails closed on
further switches after 128 boundaries in one launch. A missing or out-of-order
boundary does not authorize a switch. Foreground hooks still require the current
session and prompt; Esc is not inferred.
State stores no credentials or raw prompts, but retains the bounded reply tail,
last observed provider error and transcript path. Hook failures do not interrupt
Claude; diagnostics retain error classes and real messages, except JSON parser
errors, which log only their class to avoid private input excerpts.

### Linux managed Claude launches

The desktop-managed shell supplies the status endpoint and bootstrap token. If
an explicit credential variable is set, even empty or malformed, bootstrap is
never attempted. Keep the native `claude` executable on `PATH`: its resolved
device and inode must identify exactly one ancestor with a controlling terminal
in the hook's PID namespace. Wrappers that do not resolve to the running native
executable, unreadable or inconsistent relevant `/proc` observations, and
ambiguous ancestry fail open. The hook itself is never the owner. Desktop
independently verifies the reported process beneath its pinned terminal.

Managed hooks use a stable per-owner instance and bounded private state in the
app's socket directory. Credentials returned by registration live only in the
calling process; they are not persisted or exported. Each outgoing observation
re-registers idempotently, so busy hooks can hit the desktop's bootstrap budget
or exhaust the lock wait and miss delivery. A later eligible observation sends
its full current snapshot; missed notices and historical frames are not replayed.
For `--notify` in a managed launch, the invocation must also be a descendant
of the verified Claude owner, not a sibling command from the pane shell.

See [Claude Code hooks](https://code.claude.com/docs/en/hooks#hook-events) and the
[Hatfield 360 snapshot protocol](https://github.com/ineersa/hatfield-360/blob/main/docs/agents/agent-status-protocol.md).
