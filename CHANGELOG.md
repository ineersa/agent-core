# Changelog

User- and extension-author-facing changes, newest release first. Each release adds
its section before its tag is pushed; see [distribution](docs/distribution.md#changelog).

## 0.6.5 (2026-12-28)

### Fixed

- Reinstall or upgrade the PHAR to avoid a full temporary executable copy when the SQLite broker starts. The `hatfield` command and archive compression are unchanged.
- The terminal UI, controller and Messenger workers now request an orderly shutdown on terminal hangup so PHP can remove temporary files.
- When Hatfield 360 assigns a private PHP temporary directory to a worker, Bash commands, extension commands and external MCP servers use the original PHP scan configuration unless explicitly overridden.

## 0.6.4 (2026-12-28)

### Fixed

- Hatfield and Hatfield 360 workers now honor standing merge approval for reviewed PRs within the scope you specified, including tasks created later. Releases, force-pushes and deletions still need separate authorization.

## 0.6.3 (2026-12-27)

### Fixed

- In short sessions, filtering or closing the completion menu no longer leaves a gap between the transcript and the editor. The footer moves up as the menu shrinks.
- Restarting the terminal UI after a resize now preserves output written by other programs while it was stopped.

## 0.6.2 (2026-12-27)

### Fixed

- The terminal now redraws widgets that changed during rendering or while detached from the layout.
  Wrapped styled text no longer gains blank lines.
- Resuming a subagent while it is being cancelled no longer reports a failure instead of cancellation.
- Short MCP tool results stay inline when only a redundant copy in the structured response exceeds the output limit.
- Unreadable MCP configuration files now report the read error instead of silently disabling servers.
- Reopening a session keeps healthy subagent progress cards even if one card cannot be restored.

## 0.6.1 (2026-12-24)

### Added

- **`hatfield acp` reports how full the context window is.** After each model answer and at the end of
  `session/load` the client gets the standard `usage_update` with the numbers of the terminal's
  footer. See [context use](docs/acp.md#context-use).

## 0.6.0 (2026-12-24)

### Breaking changes

- **The built-in SafeGuard extension is gone.** Hatfield runs tool calls without asking:
  `rm`, `sudo`, forced pushes, reading secret files and writing outside the project are
  no longer stopped or asked about. Extensions can still block a call or ask for
  approval; see [tool approvals](docs/approvals.md).
  - Remove `Ineersa\CodingAgent\Extension\Builtin\SafeGuard\SafeGuardExtension` from
    `extensions.enabled`, `agents.extensions.always_on` and the `extensions:` list of
    agent files, and remove the `extensions.settings.safe_guard` section.
  - Subagents for which `agents.extensions.always_on` or their agent file still names
    the class do not start.
- **An array returned by an extension tool is always its result.** An array with
  `kind: interrupt` used to stop the run with a question to the user; now the model
  gets it as data. An extension that needs the user's approval uses a tool-call hook;
  see [extension tools](.hatfield/extensions/extension-api/docs/extension-api-tools.md#tool-call-hooks).

### Fixed

- A shell command (`!command`) sent to a failed run whose last tool call has no result is now refused with a hint to run `/repair`, like a message, instead of running and leaving the session beyond repair.

## 0.5.5 (2026-12-23)

### Added

- **An ACP client can set how long the calls to its MCP servers may take.** A server in
  `mcpServers` takes `"_meta": { "hatfield.timeoutMs": 600000 }`, the `timeoutMs` of
  `mcp.json`; until now the limit was always 30 seconds. See
  [ACP agent](docs/acp.md#mcp-servers).

### Changed

- **A SafeGuard `allow_command_patterns` entry now matches only at the start of a
  command.** Entries that previously matched in the middle of a command, such as
  in an argument, a comment or after a leading variable assignment, now ask
  again; see [allowlist entries](docs/approvals.md#allowlist-entries).

### Fixed

- A `timeoutMs` above 60 seconds now holds for an HTTP MCP server that sends nothing
  while a tool runs. Such a call failed after 60 seconds.
- MCP servers now receive the running Hatfield version instead of a fixed `0.1.0`.
- `/om-view` now shows the reason when observational memory is unavailable, such as the HTTP status, connection error, or a child-run or worktree restriction.
- Blank or non-string entries in `tui.theme_paths` now stop startup with an error naming the setting instead of being skipped silently.
- Sending a message to a failed run whose last tool call has no result is now refused with a hint to run `/repair` instead of damaging the session or being ignored after reload.
- A message that Hatfield refuses is now shown in the transcript with the reason and its text instead of disappearing.
- Finished replies and thinking blocks now always show their full text on screen instead of occasionally dropping the last streamed characters.

## 0.5.4 (2026-12-23)

### Fixed

- A session opens again after its controller process was killed, instead of staying
  locked by a leftover worker.

## 0.5.3 (2026-12-23)

### Upgrade notes

- This release includes the changes in 0.5.2, which was tagged but not published.
- Releases now ship the PHAR and both Linux binaries without waiting for macOS.
  Apple Silicon builds can be added separately. If `hatfield.darwin-arm64` is
  missing, [install the PHAR](docs/installation.md#install-the-phar) instead.

### Added

- **`hatfield acp` deletes a session.** `session/delete` closes the session if it is open
  and removes its conversation and files for good, as deleting it in `/resume` does. A
  session open in another process is refused. See
  [ACP agent](docs/acp.md#delete-a-session).

## 0.5.2 (2026-12-23)

### Added

- **`hatfield acp` closes a session and loads one that is open.** `session/close` stops
  the processes of one session and frees their memory, while the agent and its other
  sessions stay. `session/load` of an open session replays its conversation, also during
  a turn; until now it was refused. See [ACP agent](docs/acp.md#load-an-open-session).

### Changed

- **A SafeGuard `allow_command_patterns` entry no longer covers a whole chained
  command.** It exempts only the command it matches, so with `git status` allowed,
  `git status && rm -rf build` now asks. If you relied on one entry for a chain, add
  an entry per command or one that contains the whole chain; see
  [allowlist entries](docs/approvals.md#allowlist-entries).

### Fixed

- The first model request in a new or resumed session waits for MCP discovery on
  both the direct and CLI tool surfaces, including servers supplied by ACP clients.
  If the [startup limit](docs/mcp.md#find-mcp-tools) expires, the session continues
  with the tools discovered so far.
- Leaving a session right after it started or was loaded no longer takes 5 seconds: a
  worker that was told to stop while it was starting missed the signal.
- Failures say why. Log entries that named only an exception class now contain its
  message, with credentials removed, and PHP warnings and notices are logged. Errors
  shown for rejected or failed tool calls, a history selection, an extension setup
  action, a session start and a Grok sign-in add the original reason to their text.
- The startup header lists every problem found while loading prompt templates and
  agents, with its reason. Until now it showed only name conflicts.
- A failed read or write now says why, for example "Permission denied" or "No space
  left on device", in tool results, error messages and the log. Creating a session no
  longer reports every failure as "path already exists".
- A session event log that exists but cannot be read is an error. Until now the
  session looked empty.
- An agent lifetimes file or an installed task-workflow skill that cannot be read is
  kept, with a warning in the log. Until now it was overwritten. While the lifetimes
  file cannot be read, starting or resuming a subagent fails with the reason.
- `sudo` is refused even when a SafeGuard allowlist entry matches the command.
- Viewing an image no longer hangs when the image cache cannot be written or no
  size fits the provider limit. The original file is used, with a warning.
- A broken `~/.hatfield/ai-catalog.yaml` is no longer ignored in silence and then
  overwritten. Hatfield starts with the bundled catalog and shows the reason in the
  startup header and the log; `hatfield providers:update` refuses to run and leaves
  the file unchanged.
- The system prompt and context no longer appear twice in the model's messages
  after a session that only ran shell commands is resumed, prompted and reopened.
- After a run failed in the middle of its tool calls, a reopened session no longer
  adds the old tool results to a later batch.
- A tool call with invalid arguments, or one cut off by the output limit, no longer
  runs with empty arguments on OpenAI-compatible providers. The request is retried
  and the cause is shown.
- A subagent call sent to the background with Ctrl+B keeps its deadline when the
  tool worker crashed just before. Until now its child could run past the deadline
  until the session was opened again.
- Quitting stops all background jobs of the session. Until now jobs were stopped
  one after another, so jobs that ignored the stop signal could leave later ones
  running.
- The last output of a worker that has just exited is no longer lost. The screen
  could stay on "Working..." because of it.
- A background job result or agent message that arrives during compaction is
  handled when the compaction ends or is cancelled, instead of waiting for your
  next message.
- A provider error that arrives while a run is being cancelled is written to the
  log instead of being dropped.
- After an internal worker failure, a new message continues the session without
  reopening it.
- The terminal interface keeps updating when the system clock is set back.
- Changing the system clock no longer stops a session that is starting, ends the
  shutdown grace early or reports "Session bootstrap timed out".
- `view_image` in a subagent checks the model the subagent runs on. Until now it
  checked the default model, and refused images a vision model could take.
- Saving a sign-in no longer replaces an `auth.json` that cannot be read, which lost
  the credentials of the other providers. The error names the file and the reason.
- A path setting such as `~bob/data` is refused, and `~.cache` is a relative name.
  Until now both silently became a path beside your home directory.
- The MCP tool catalog of a session is kept under `sessions.path` like its other
  files, not always under `.hatfield/sessions`.
- Compaction counts tool calls and all thinking. `/compact` no longer refuses a
  session full of large edits, and `compaction.keep_recent_tokens` keeps about as
  much as it says.
- ACP clients are told when `ai.default_model` is unavailable and another model is
  used, as the TUI does at startup.
- `/repair` keeps the name of a tool call that never started.
- A compaction that an extension cancelled is shown as "Compaction cancelled: …"
  with its reason, not as a failure.
- Accepting a completion with the cursor inside the text no longer garbles the
  prompt. The completion replaces the end of the text and the cursor follows it.
- When a pasted image cannot be read, removing its placeholder leaves the cursor
  at the end of the prompt instead of the start.
- A refused or failed input in a subagent's view no longer leaves a running
  spinner behind. Send and cancel failures stay in the status panel until the next
  submit.
- A subagent's view no longer stays on "working" after the subagent ended when a
  later event of the same batch could not be shown.
- The observational-memory plugin for Claude Code and AGY no longer stays broken
  after it was installed with an Extension API that does not match it. It reports
  the error, and the next start installs again.

## 0.5.1 (2026-12-23)

### Fixed

- The footer no longer disappears, and typed text no longer lands one row too
  high, when the terminal asks for a redraw at an unchanged size (`SIGWINCH`).
  This happened when Hatfield was started near the bottom of the terminal and the
  transcript was still short.

## 0.5.0 (2026-12-22)

### Breaking changes

- **`HATFIELD_AGENT_TRANSPORT_DSN` and the `agent` queue are removed.** Subagent
  launches now use the ordinary `tool` queue. Remove the variable from your
  environment and scripts; Hatfield no longer reads it.

### Upgrade notes

- This upgrade is one way. Before upgrading, stop every running Hatfield session
  in the project: the first start migrates the project database.
- Let running `subagent` and `agent_resume` calls finish, or cancel them, before
  upgrading. A call that was still running normally continues when the session is
  opened again, until its child finishes or it times out. If it stays running,
  press Esc, and if the session then stays on cancelling, run `/repair`.
- Children launched before the upgrade have no `agent_id` any more. Sessions with
  such children open and continue as before, but `agent_resume`, `agent_retrieve`,
  `agent_steer` and `agent_cancel` cannot address them.
- If a session was closed during the upgrade with a subagent launch still queued
  on the removed `agent` queue, `/repair` starts it again.

### Changed

- A `subagent` or `agent_resume` call that times out now returns an error result.
  The text is unchanged.
- Cancelling the parent run no longer cancels backgrounded children. They keep
  running under their original deadline and still report back. A child whose call
  is still waiting is cancelled with its parent, as before.
- The progress of a running child is no longer stored in the parent session. Its
  last state is stored with the tool result. Cards of older sessions still show.
- The children of a session are kept only in the project database. Hatfield no
  longer writes `registry.json`, or `metadata.json` and `handoffs/index.json` for
  a child; existing files are left alone. Handoff files are unchanged.
  `agent_retrieve` in `debug` mode no longer returns `metadata_path`.
- `agent_retrieve` in `metadata` mode describes the child's latest call only.
  After a resume it no longer shows the failure reason of an earlier call.
- `agent_resume` checks the child's own event log. It no longer refuses a finished
  child because status data of an earlier session start is missing.
- Log entries about the event files of children are now named
  `session.event_store.*`, like those of sessions, instead of
  `child_event_store.*`.

### Fixed

- A subagent launch interrupted by a crash now continues with one running child.
  Before, the repeated launch could fail while its child kept running.
- An `agent_resume` that cannot start leaves the child as it was, so it can be
  resumed again.
- An `agent_resume` that failed because the project database could not be read or
  written no longer blocks the next attempt.
- The task of an `agent_resume` that timed out or was cancelled before the child
  started it no longer runs together with the next resume, and a late cancel of an
  earlier call no longer stops that resume.
- Cancelling a run also stops a `subagent` or `agent_resume` call that was just
  starting. Its child could keep running unnoticed.
- When a tool worker crashes during a `subagent` or `agent_resume` call and the
  parent is then cancelled, the child can be resumed again.
- A `subagent` or `agent_resume` call ends when it is cancelled or times out, also
  when the event log of its child is damaged.
- A child stopped by a timeout is recorded as finished without `/repair`, also when
  Hatfield was closed before the child stopped.
- `/agents-live` and the background work list show an `agent_resume` child from the
  start of the call, not only after its first event.
- A child that is still stopping is shown as cancelling, not as cancelled, and
  progress of an `agent_resume` call names that tool.
- The card of a finished foreground subagent shows its status, usage and model
  again after the session is reopened.
- A tool call of a child that was running when Hatfield was closed no longer fails
  with "Operational relationship for run ... is missing" after the session is
  reopened.
- `/repair` says that it cancelled running subagents. Before, it reported "No
  repairable corruption detected".
- A backgrounded child keeps its deadline when the tool worker that started it
  crashes. Before, it could run without one until the session was opened again.
- Deleting a session also deletes its subagent records and the run states of the
  session and its children from the project database.
- An oversized tool result that is shortened only when it is sent to the model
  no longer saves another full copy on every request. The copy is reused, so the
  path in the notice also stays the same between requests.
- The saved file of an oversized MCP result no longer holds the same text twice,
  and the size in the notice is that of the text alone.

## 0.4.4 (2026-12-22)

### Changed

- `hatfield session:list` no longer loads extensions, so a slow or broken
  extension cannot delay or fail it.

### Fixed

- `hatfield session:list` now says when the project database needs migration. If
  the database is too old to read, it exits with status `3`, prints nothing on
  standard output, and explains on standard error to start `hatfield` once in
  that project, together with the original database error. It never migrates the
  database itself.
- `--model` and `--reasoning` with `--resume` now change only the resumed
  session. They no longer overwrite `ai.default_model` and
  `ai.default_reasoning` in your user settings.

## 0.4.3 (2026-12-21)

### Upgrade notes

- This upgrade is one way; downgrading is not supported. Before upgrading, stop
  every running Hatfield session in the project. The first start migrates the
  project database, and the migration cannot be undone. Hatfield 0.4.2 and older
  cannot use the project afterwards: they exit with a `no such column` or
  `has no column named` error, and a session left open in an older version loses
  its next prompt.

### Changed

- **Smaller project database writes.** Saving a run no longer rewrites one row
  per tool call and per open question; Hatfield keeps only each run's owner,
  parent, status and last event sequence there. The tables
  `run_operational_tool_call` and `run_operational_human_input` are dropped.
- **Extension API:** `DTO\AfterSessionDeletedHookContextDTO::$parentRunId` is
  now always `null`. It was set only for session forks, which Hatfield no longer
  creates. The type is unchanged.
- About 1,560 lines of unused or duplicated production code are removed from the
  run pipeline, stored run data, session replay and subagent launch, with no
  intended change to behaviour. Sessions, queued messages and event logs written
  by 0.4.2 and older are still read.

## 0.4.2 (2026-12-21)

### Fixed

- **Hatfield 360:** when a background job ends after its turn, the script count is
  reported as unknown for five seconds or until the next turn starts, so a lead
  does not get an idle notice with the interim reply before the job's result is
  handled.

## 0.4.1 (2026-12-21)

### Added

- **Extension API:** `Session\DTO\SessionContextUsageDTO` adds an optional
  trailing read-only parameter `public ?string $reasoning = null` carrying the
  answering call's clamped reasoning effort during a live stream or the current
  clamped selection otherwise (`null` when unknown). Existing three-argument
  constructor calls remain compatible.
- **Hatfield 360:** report effective reasoning effort on `session.snapshot`
  once the desktop app announces `"snapshot.reasoning"` in its
  `worker.capabilities` reply (Hatfield and Claude Code report known effort;
  AGY sends `null` as not reported).

### Changed

- **Bash output:** when output is cut, the notice shows the start and end of the
  output by lines, the exact range of omitted bytes, and a command that reads
  the omitted part from the saved file.
- **Hatfield 360 and system prompt:** when the user authorizes repeated actions
  for a named task, such as updating its issue and resubmitting its pull
  request, agents are told not to ask again for each repeat on the same
  targets. Any other authorization still covers one action, and merging,
  releasing, force-pushing and deleting always need their own. This is
  instruction text; nothing enforces it.

### Fixed

- **Hatfield 360:** clear cached background counts on a session mismatch so
  `turn.ended.pendingWork` does not report stale counts from another session,
  and emit `schedules: []` on `session.snapshot` once all schedules clear so
  leads observe background work settling.

## 0.4.0 (2026-12-21)

### Breaking changes

- **Extension API: unused capabilities are removed.** No bundled extension
  used them, and they have no replacement. Remove calls to them, and remove
  the methods from your own implementations of the interfaces, such as test
  doubles. All in `Ineersa\Hatfield\ExtensionApi`:
  - `ExtensionApiInterface::agent()`, with `Agent\AgentRunnerInterface`,
    `Agent\AgentCallRequestDTO` and `Agent\AgentToolDTO`.
  - `ExtensionApiInterface::sessionEvents()`, with
    `Session\SessionEventReaderInterface`, `Session\SessionEventDTO` and
    `Session\SessionEventReaderException`.
  - `ExtensionApiInterface::registerToolResultHook()`, with
    `Tool\ToolResultHookInterface`, `Tool\ToolResultContextDTO`,
    `Tool\ToolResultDecisionDTO` and `Tool\ToolResultDecisionKindEnum`.
    Result hooks only observed results; a replacement never reached the
    model.
  - `Tui\TuiExtensionContextInterface::formatRolePrefix()` and
    `turnRowsInDisplayOrder()`.
  - `Prompt\PromptContributorProviderInterface` and
    `Tool\ToolCallRewriteHookProviderInterface`. Only Hatfield implemented
    them.

  Unchanged: `Agent\ThinkingLevelEnum`, asynchronous extension-agent jobs,
  tool-call hooks with approvals, argument rewrite hooks
  (`registerToolCallRewriteHook()`), `Command\CommandRegistryInterface`, and
  the TUI context's `setStatus()`, `setExtensionWarning()` and
  `formatMuted()`.
- **`hatfield --transport` is removed.** The in-process transport it selected
  no longer worked; Hatfield always runs through its controller process.
  Remove the option from scripts and aliases.
- **An invalid `HATFIELD_BINARY_PATH` is now an error.** A value that names no
  readable file used to be ignored, and Hatfield fell back to the running
  PHAR or the source checkout. Correct the path or unset the variable.

### Upgrade notes

- The `task-workflow` plugin for Claude Code and AGY needs the Extension API
  package of this release. Update the plugin after this release is published.
  If a start reports that the installed Extension API does not match the
  plugin version, start it again: it installs its dependencies again.

### Changed

- About 6,600 lines of unused or duplicated production code are removed,
  with no intended change in behaviour beyond the items listed here.
- Building from source: `scripts/build-distribution.sh` is replaced by
  `castor distribution:build --static --verify`, which holds one build lock
  across the PHAR, the native binary and verification.
  `castor distribution:build-static` takes the same lock, and `SHA256SUMS`
  lists every release artifact present in the output directory.

### Fixed

- The `task-workflow` plugin no longer keeps an installation whose host
  cannot load against the installed Extension API. It reports the error and
  installs again on the next start.

## 0.3.13 (2026-12-20)

### Upgrade notes

- Before upgrading, resume any sessions interrupted during a history write
  with the previous version, then stop Hatfield. Back up session directories
  and the matching application database together. Older versions cannot read
  upgraded session queues; restore the backup to downgrade.
- Each queue upgrades automatically on first open. Allow temporary disk space
  for a second copy of its queued payloads.

### Changed

- Hatfield writes less data on each model turn. It no longer saves a temporary
  copy of the conversation in `events.jsonl.append.work`, and reserving a
  queued request no longer rewrites its body.

### Fixed

- `/repair` can resume interrupted compaction, advance eligible follow-ups on
  finished sessions and recover pending shell commands after `/history`.
  If the session has changed since the repair request, run `/repair` again.
- Parent cancellation now preserves completed child results. Resumed children
  no longer inherit a previous invocation’s terminal result.

## 0.3.12 (2026-12-20)

### Upgrade notes

- **Before upgrading**, stop older Hatfield versions. If a session is still
  waiting on `code_mode`, run `/repair` in Hatfield 0.3.11 first. This release
  removes that repair path. On startup it migrates `.hatfield/state.sqlite`,
  discarding code-mode jobs, deferred calls and background notifications while
  preserving Bash jobs and session history. Do not share the migrated database
  with older releases. The migration does not stop scripts or delete their files.
- If you switch PHP installations while compressed model requests are queued,
  use PHP with `zstd` to resume them. Without it, the worker stops and leaves
  those requests queued.

### Added

- Schedules accept compact intervals. Tool descriptions now show result formats
  and numeric limits.
- Hatfield compresses large queued model requests when `zstd` is available.

### Fixed

- After `/resume`, a parent session can continue its own completed child agents
  when their saved history confirms the outcome.

## 0.3.11 (2026-12-17)

### Added

- The status row below the editor summarizes active schedules and the earliest
  next run in local time. `/schedule` lets you step through schedules with ↑/↓
  to inspect each command, interval, local next run and expiry before requesting
  cancellation.

### Fixed

- Native release builds now download the pinned PHP 8.5.14 source archive
  directly from php.net before SHA-256 verification so releases do not stall on
  lagging release metadata mirrors.

## 0.3.10 (2026-12-17)

### Fixed

- Native binaries and release builds now pin PHP 8.5.14 so release packaging
  publishes Hatfield with the 0.3.8 and 0.3.9 changes.

## 0.3.9 (2026-12-17)

### Upgrade notes

- Resuming an existing session with a recognized 4 KiB SQLite queue database
  automatically runs a one-time rebuild to 1 KiB pages before the queue broker
  becomes ready, with no flags or manual action required. Back up important
  sessions offline first if needed; the rebuild requires up to twice the queue
  database size in temporary free space and counts toward broker startup
  timeout. The session history database is unaffected.

### Fixed

- Automatically rebuilds recognized existing 4 KiB session SQLite queue
  databases to 1 KiB pages once at broker startup before readiness so resumed
  sessions share the lower write overhead of new sessions.

## 0.3.8 (2026-12-17)

### Added

- Hatfield logs `tui.stdin.closed` when the terminal stops reading input. The
  report compares terminal and process-group information at session startup and
  input loss without recording keystrokes. This does not restore lost input.

## 0.3.7 (2026-12-17)

### Added

- See elapsed time while Hatfield works and a compact summary with the local
  finish time after each turn. Bash commands show their start time and duration.
- Track background jobs with individual timers. Highlight a command in `/bg`
  to inspect its owner, PID and start time without requesting cancellation.
  `/agents-live` shows timing for agents.

### Fixed

- Background agent prompts stay collapsed from the first frame. Press Ctrl+O
  to expand them.
- The terminal stops watching standard input after a failed read or end of file.

## 0.3.6 (2026-12-16)

### Fixed

- Hatfield now checks the `@` file completion index once a minute instead of
  every 30 seconds and skips disk writes when the index is unchanged. To pick
  up new paths immediately, run `hatfield completion:file-index:refresh`.

## 0.3.5 (2026-12-16)

### Upgrade notes

- Newly created session SQLite queue databases use 1 KiB pages; existing queue
  databases keep their current page size with no automatic migration, manual
  step or new settings.
- Queue storage uses `secure_delete = FAST`, so deleted queue payloads may
  remain in freed database pages until those pages are reused or the database is
  vacuumed.

### Fixed

- Reduced SQLite message queue write overhead with 1 KiB pages for new queue
  databases, a fixed 4,000-page WAL autocheckpoint threshold and
  `secure_delete = FAST`.

## 0.3.4 (2026-12-16)

### Upgrade notes

- The session database migration adds `client_system_prompt_override`. Existing
  sessions keep their current behavior.

### Added

- `hatfield acp --temporary --tools=none` now offers isolated, single-prompt
  sessions with a client system prompt in `override` mode.
- `hatfield session:list --storage` shows the largest sessions first, with a
  breakdown of file sizes, without reading conversation content.

### Fixed

- Extension commands such as `/tasks-init` now show progress immediately.
  Their results stay above any prompts submitted while the command was running.

## 0.3.3 (2026-12-15)

### Fixed

- OpenAI no longer rejects requests with `Invalid schema for function
  'agent_cancel': null is not of type "string"`. The `agent_id` schema of
  `agent_cancel`, `agent_resume`, `agent_retrieve` and `agent_steer` now
  carries a valid pattern. Affected sessions can continue after upgrading.

## 0.3.2 (2026-12-14)

### Breaking changes

- **Use `agent_id` to address a child.** Update scripts and agent instructions
  for `agent_resume`, `agent_retrieve`, `agent_steer` and `agent_cancel`.
  Replace `artifact_id` or `agent_run_id` with the `agent_id` returned by
  `subagent` (for example, `otter-4821`). It stays the same across resumes
  and is valid only in the parent session. The old IDs are available for
  diagnostics through `agent_retrieve` with `mode=debug`, not as selectors.
  See [agents](docs/agents.md#child-agent_id).

### Added

- Child cards, `/agents-live`, background work and notifications show the
  child's `agent_id` so you can distinguish agents with the same definition.
- The footer and `/usage` distinguish the model and reasoning level answering
  a request from the selection for the next request. For extension authors,
  `getContextUsage()` reports the answering model during streaming and a
  `null` context window if that model differs from the selection.

### Fixed

- Extension messages, including Hatfield 360 peer mail and app notices, no
  longer dismiss `ask_human` questions or approvals. Messages stay queued
  until the wait resolves, and a full mailbox no longer blocks your answer.
- A delayed stream-start event no longer makes a finished response look active.
- Concurrent schedulers avoid duplicate file mention index refreshes.

## 0.3.1 (2026-12-12)

### Breaking changes

- **Hatfield tool arguments now use snake_case.** Update scripts and agent
  instructions for these tools on both CLI and direct/ACP surfaces. The old
  spellings are rejected, not aliases:
  - `task_list`: `perPage` → `per_page`.
  - `move_task`: `acceptedHead` → `accepted_head`, `prTitle` → `pr_title`,
    `prBody` → `pr_body`.
  - `read_worker`: `includeToolOutput` → `include_tool_output`.
  Third-party extensions, MCP schemas and the Hatfield 360 wire protocol are
  unchanged. See [extensions](docs/extensions.md).
- **Process and documentation lists now print JSON instead of TOON in the CLI.**
  Use `hatfield tools bg_status --action list | jq '.processes'` or
  `hatfield tools hatfield_docs --operation list | jq '.documents'`.
  CLI discovery and help remain TOON. Reading a document still returns Markdown.
- **Background process listings are compact by default.** `command` shows the
  first line, up to 120 characters including `…` when shortened. Add `--verbose`
  for the full command, `pgid` and `log_path`. Check `exit_code` for failures:
  `status` stays `finished` even for nonzero exits.

### Upgrade notes

- If you use Task Workflow, update `ineersa/hatfield-ext-task-workflow` as well
  as Hatfield. Restart Hatfield to load the new tool schemas.

## 0.3.0 (2026-12-12)

### Breaking changes

- **Explicit subagent tool lists no longer inherit global MCP tools.** If a
  custom agent needs them, add `"mcp:*"` to its `tools` list or use narrower
  selectors. For example, `tools: [bash]` grants only Bash; `tools: [bash, "mcp:*"]`
  also grants global MCP tools. Omit `tools` to inherit the eligible tool set.
  See [MCP availability](docs/mcp.md#availability-and-child-inheritance).
- **`reviewer` and `verifier` are no longer bundled.** Change workflows that
  name those agents to use the `code-review` skill. Existing installed agent
  files are not deleted.

### Upgrade notes

- [Code review](docs/code-review.md) now runs in the main conversation alongside
  one background `auditor`. Main checks and reports all findings. A second cycle
  is optional; if it leaves actionable or unresolved issues, main stops and asks
  for direction. Update custom review instructions and the installed auditor to
  match. Back up customizations before using `hatfield agents:init --force`,
  which replaces all five bundled agent files.

### Added

- Set `tools: []` in an agent definition to give that child no tools.

## 0.2.2 (2026-12-12)

Hatfield no longer silently runs a prompt on another model when the one you
requested is unavailable. Choose an available model or omit `--model`.

### Fixed

- When you start a new session with `--prompt`, an unavailable `--model` or an
  invalid `--reasoning` now stops startup with an error before Hatfield creates
  the session. If a front-end sends either value in a `start_run` request, the
  controller returns `command.rejected` with the same error.

## 0.2.1 (2026-12-12)

A session can start with no tool for the model to see, a long tool argument can come
from stdin, and the model gets a next step instead of polling.

### Added

- **`--tools=none` starts a session whose model sees no tool.** No built-in,
  extension or MCP tool is offered, `ask_human` included, and the request to the
  provider carries no tool definition. `none` is valid only alone: `--tools=none,read`
  is refused. An empty `--tools` still means every tool. See
  [Limit the tool set](docs/tools.md#limit-the-tool-set).
- **A tool argument read from stdin, in `hatfield tools` and `hatfield mcp`.** For a
  long or multiline value, write `--<argument>:stdin` in place of
  `--<argument> value`: `hatfield tools update_task --task 7 --body:stdin < issue.md`.
  - The value is one nonempty UTF-8 text of up to 256 KiB, read from a file, a pipe
    or a heredoc. Newlines are kept. A quoted heredoc keeps the shell from expanding
    `$variables` or backticks.
  - One argument of a call can read stdin. The usual schema typing applies, so a
    list or an object is JSON.
  - `update_task` returns the issue's metadata without repeating its body; use
    `read_task` for the full text. See
    [The hatfield CLI in bash](docs/tools.md#the-hatfield-cli-in-bash).
- **A readable tail when Bash output is cut at the log read bound.** The notice
  ends with a short text tail of the output and a `sed` command that reads lines
  from the saved file. A tail with NUL bytes gets a hex command instead. See
  [Bash results and timeouts](docs/tools.md#bash-results-and-timeouts).
- **Guidance against polling.** After starting background work, the system prompt
  tells the model to continue other work or end its turn, and to inspect status or
  logs only to decide, diagnose or answer a progress request. The receipts of a
  background Bash call and of a child moved to the background say the result
  arrives by itself. An `agent_retrieve` that finds no handoff yet says not to
  poll. `agent_steer` and `notify_parent` confirm that a message was queued, not
  that it was read.

### Fixed

- `--tools` and `--tools-excluded` now hold in every process of a directly launched
  controller, as `hatfield agent --controller` starts one. The processes that build
  provider requests and run tools used to offer and run an excluded tool while the
  controller's own prompt honored the filter. A filter given on the command line
  wins; an omitted one falls back to `HATFIELD_TOOLS` or `HATFIELD_TOOLS_EXCLUDED`.

## 0.2.0 (2026-12-11)

The model now reaches most tools and MCP servers through a `hatfield` command in bash,
and code mode is gone. This release has breaking changes for settings, MCP
configuration and extensions.

### Breaking changes

- **Code mode is removed.** The `code_mode` tool, its PHP script runtime and all of
  its settings (`tools.code_mode.*`) are gone. Leftover `tools.code_mode.*` keys are
  ignored; remove them from your settings files. See
  [Removed settings](docs/settings.md#removed-settings).
- **`replace` and `replace_all` are removed.** These script-only file tools existed
  only for code mode. Use `edit`, or `sed` in bash.
- **The per-server MCP `discovery` setting is removed.** A `discovery` key in
  `mcp.json` is ignored. How the model reaches MCP tools now follows the
  tool surface.
- **New `tools.surface` setting, default `cli`.** See [tool surfaces](docs/tools.md#tool-surfaces).
  - `cli` (default, TUI and headless): the model is offered `bash`, `ask_human`,
    `view_image` and the agent tools. It reaches every other tool, MCP and extension
    tools included, from bash with `hatfield tools` and `hatfield mcp`. `read`,
    `write` and `edit` are not offered, and `hatfield tools` does not reach them;
    bash does their work. A run or subagent whose tools leave out bash is offered
    all of its tools directly.
  - On `cli`, a `--tools` list or an agent definition that names `read`, `write` or
    `edit` gets no file tools, and an extension's tool call hooks for those tools do
    not fire.
  - `direct`: every tool and every MCP tool is offered directly with its schema, as
    before.
  - A call that a tool hook would send for approval is denied through the CLI, with
    the hook's message. Such a tool runs only on `direct`.
  - SafeGuard's path rules (writes outside the working directory, protected file
    reads) apply to the `read`, `write` and `edit` tools, which `cli` doesn't offer.
    On `cli`, file access goes through bash, which SafeGuard classifies as a command.
- **ACP sessions always run `direct`**, whatever `tools.surface` says, so the editor
  sees and approves each tool call. Bash in ACP gets no `hatfield` CLI.
- **Extension API: `ToolRegistrationDTO::runtimeDefinition` is removed**, without a
  deprecation period. An extension that still passes `runtimeDefinition:` fails when
  it constructs the DTO, with PHP's unknown named parameter error; drop the argument.
  On `cli`, the model learns an extension tool from the first sentence of its
  `description` and its schema; see
  [registering extension tools](.hatfield/extensions/extension-api/docs/extension-api-tools.md).

### Upgrading

- Code mode was off by default, so a default setup used to offer every tool
  directly. To keep that, set `tools.surface: direct`.
- A session from an older version that was waiting on a `code_mode` script cannot
  continue on its own. Run `/repair` in it: the pending call fails with an error
  result saying the script's result is lost, so the turn can finish. Repair also
  stops that session's code mode scripts and removes their records and files, which
  ends that work for older Hatfield versions too. Other sessions are not touched.
  See [Repair safely](docs/session-storage.md#repair-safely).
- A `SYSTEM.md` override needs the new `{hatfield_cli}`, `{mcp_servers}` and
  `{scratch_directory}` placeholders; without them those sections are left out. See
  [the system prompt](docs/system-prompt.md#placeholders).
- This release has no database schema change. Older Hatfield versions can still use
  the same project's database.

### Added

- **GPT-6.3 Astra** in the ChatGPT provider, with text/image input, local function
  tools and reasoning efforts from `low` through `max`. Run
  `hatfield providers:update` after upgrading to refresh an existing catalog.

- **The `hatfield` CLI in bash.** On the `cli` surface, a bash call can run:
  - `hatfield mcp servers` to list the MCP servers in scope with their state
    (`connected`, `connecting`, `needs_auth`, or `failed` with the server's error);
  - `hatfield mcp search <query> [--server <name>] [--limit <n>]` and
    `hatfield mcp describe <server>[/<tool>]` to find MCP tools;
  - `hatfield mcp <tool> --<arg> <value> …` to call one;
  - `hatfield tools` to list the run's other tools, `hatfield tools <tool> --help`
    for one tool's arguments, and `hatfield tools <tool> --<arg> <value> …` to call it;
  - `hatfield mcp --help` or `hatfield tools --help` for the short help.
  `mcp` and `tools` are ordinary commands, shown by `hatfield list`; `mcp:auth` and
  `mcp:logout` are listed as `mcp`'s sub-commands (`hatfield mcp auth <server>`
  still runs `mcp:auth`). A name `hatfield tools` does not list is an unknown tool
  (exit `2`).
- **Typed flags.** Each top-level argument is a `--flag` typed from the tool's
  schema. A list or object flag takes JSON, and the usage line shows its shape.
- **Output for scripts.** A successful call prints the tool's data as JSON for `jq`,
  or its text unchanged. Errors, refusals and usage errors go to stderr. The exit
  code tells them apart: `0` success, `1` the call failed, `2` usage, `3` refused.
- **Prompting for the CLI.** On `cli` with bash, the system prompt's `<hatfield_cli>`
  section describes the commands and lists the tools `hatfield tools` reaches, and
  `<mcp_servers>` lists the configured MCP servers in scope.
- **Skills, capped-output notices and bash's retained-log notices name no file
  tool.** They say to read the file, in parts or by searching it, in the same words
  on both surfaces.
- **The scratch directory is named in the system prompt.**
- A `hatfield` call belongs to the bash call that runs it: bash's timeout and the
  run's cancellation stop it, and a scheduled bash job cannot use it.

### Fixed

- Prompt templates typed with capitals (`/Review`) expand.
- A custom theme replaces a bundled theme of the same name.
- Help texts for Ctrl+D, Ctrl+B, Ctrl+P and `/repair` are corrected, and `/hotkeys`
  lists Ctrl+R.
- The Hatfield 360 plugin for AGY finds session titles, reports turn completion and
  delivers inbound mail without AGY's language-server variables.

### Documentation

- The guides served by `hatfield_docs` were reviewed against the code, and new
  guides cover the system prompt, the CLI, themes, extensions and common tasks.
