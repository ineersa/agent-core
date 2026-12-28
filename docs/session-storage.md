---
builtin: true
description: Read when resuming, renaming or listing sessions, repairing an interrupted session, or planning backups and storage cleanup.
---

# Sessions and history

Each session has one identity: `session_id === run_id`. Child agents have their
own run identity; their events and handoffs are stored under the parent session's
`artifacts/agents/` directory. A new interactive draft immediately has a session row and stores its
selected model and reasoning there, without starting a model run. Its first
submission promotes that same session and sets its name from the input.

Unpromoted drafts are hidden from session lists and cannot be resumed. Closing
Hatfield normally or with SIGINT/SIGTERM/SIGHUP removes the current unpromoted
draft, as does leaving it with `/new` or `/resume`. `/reload` discards an unpromoted draft
and opens a fresh one. SIGKILL or a crash can leave hidden drafts behind; there is
no automatic cleanup of those leftovers. Promoted sessions are retained, unless
the session is temporary (see below).

## Temporary sessions

Use `hatfield --temporary` or `/temporary` for one-off work with large outputs
when you won't need to resume or keep the transcript. The footer
shows `temporary` instead of a session ID, because the ID will not be usable
later: the session, its child agents and the whole session directory are
deleted when you leave it with a final quit or a session switch. An unsubmitted
temporary draft is discarded like any draft.

Temporary sessions never appear in `/resume`, `session:list` or completion and
cannot be resumed: `--temporary` is refused together with `--resume`, and
`/reload` is refused inside a temporary session because the relaunch cannot
carry the status. Use `/new` first to reload into a normal session.

A temporary session left behind by a crash or SIGKILL is removed by a scheduled
cleanup once a day has passed with no accepted input or metadata write. The rule is age
only, so a temporary session left open and idle for a day is removed as well.

## Daily commands

| Command | Action |
|---|---|
| `/new` | Start a new conversation |
| `/temporary` | Start a conversation that is deleted when you leave it |
| `/resume` | Pick a saved session and continue it |
| `/rename` | Change its display name, not its identity |
| `/history` | Select a conversation position; does not revert files |
| `/reload` | Reload the current session |
| `/repair` | Apply explicit repair to the current session; no arguments |

From a shell, `hatfield --resume=<id>` opens a stored session. `hatfield --cwd <dir> --resume=<id>`
opens one for another project. `hatfield session:list --json` lists the IDs.
`--resume` and `--temporary` cannot be combined.

Resume refreshes the system prompt, project instructions, skills and agent catalog.
Conversation messages and compaction summaries remain. This does not start a model
turn or refresh existing children. Changed instructions/tool schemas can reduce
provider prompt-cache reuse.

During restoration, execution input stays blocked until the transcript is verified
and caught up. Failed restoration leaves the session unattached; use reload,
resume, new session or Escape rather than assuming an empty transcript is usable.
Pending human questions are cancelled on attach, not silently answered.

## List sessions from the CLI

Use `session:list` to discover persisted sessions without starting Hatfield or
requiring an integration to have observed them running:

```sh
hatfield session:list --json --cwd /projects/example --limit 5
hatfield session:list --json --since 2026-11-11T00:00:00Z --limit 20 --offset 5
hatfield session:list --json --query restoration
```

`--cwd` defaults to the invocation directory and selects the same store as
`hatfield --cwd <directory> --resume=<id>`. Only that store is listed; linked
worktrees are separate scopes when they use separate stores. `sessions.path`
locates the transcripts, not a second catalog. In JSON, `scope.cwd` is the
canonical resume context. Each row's `cwd` is the directory recorded in that
session, which may differ or no longer exist. Use `(scope.cwd, sessionId)` as
the scoped identity; `sessionId` is a string.

Filters combine before paging: `--since` is inclusive, `--until` is exclusive
(both require RFC3339 timestamps with timezones), `--query` is a case-insensitive
literal substring of the picker title or ID. Results
sort by last activity, then numeric ID, both descending. The default `--limit`
is 50 (1–200); `--offset` defaults to zero. Offset pages are not a snapshot:
deduplicate by scoped identity and reset paging when refreshing.
Sparse title searches may scan the selected date range in batches to preserve
the exact picker title and Unicode matching rules.

On success, `--json` writes one object with `version: 1`, `scope: {cwd}`,
`sessions` (rows with `sessionId`, `displayTitle`, `cwd`, `createdAt` and
`updatedAt`), and `nextOffset` (an integer or `null` when exhausted). Times are
in UTC; `updatedAt` describes persisted activity, not live or closed state.
The command lists the existing catalog; it does not start or resume a session.
Normal Hatfield CLI initialization still applies, including loading configuration,
but extensions are not loaded. The selected project needs an initialized session
database.

`session:list` never migrates the project database. An older database that can
still be read is listed normally. If the read fails with a database error and
migrations are pending, the command exits with status `3`, writes nothing to
standard output, and reports on standard error that the project database needs
migration, followed by the original database error. Start `hatfield` once in that
project to migrate it. A locked database is not reported this way, even with
migrations pending: retry instead. Other errors use the normal Hatfield
diagnostics and nonzero exit status.

### Find large sessions

Run `hatfield session:list --storage --limit 10` to see the ten largest visible
sessions. This read-only table counts logical bytes (file lengths, not allocated
blocks or reclaimable space) under each session ID. It scans file metadata for
all matches before paging, largest total first, then highest numeric ID. The same
`--cwd`, activity bounds, `--limit` and `--offset` apply. Don't combine `--storage`
with `--json` or `--query`: the report doesn't look up titles or prompts.

Each file counts once: parent events, child events, the queue database and
its SQLite sidecars, retained tool attachments (parent and child), or other
files (including indexes, pasted images and handoffs). `incomplete` means only measured bytes are
shown: a session directory or parent log was missing, metadata couldn't be read,
or an entry such as a symlink was skipped. Live files may change during the scan.

## History selection

`/history` lists user prompts and final assistant answers, not reasoning or
intermediate tool responses. Use `Older entries...` / `Newer entries...` to page.

- Selecting a **user prompt** positions context before it and restores that prompt
  to the editor.
- Selecting an **assistant answer** keeps the answer in context and loads the next
  user prompt, if present.
- Selection alone neither runs the model nor discards forward history. A later
  context-changing action can discard the forward branch.
- File changes are never undone. Check Git separately.

Resume preserves the selected position. Draft edits made during attach are not
overwritten by restored text. There is no session-tree browser or `/tree` command.

## Storage and backups

Default storage is project-local:

```text
.hatfield/state.sqlite                # application metadata and coordination
.hatfield/sessions/<id>/events.jsonl   # canonical conversation history
.hatfield/sessions/<id>/messenger-queue.sqlite  # session message queue (pending work)
.hatfield/sessions/<id>/history-index.sqlite     # derived history index
.hatfield/sessions/<id>/artifacts/agents/<artifact_id>/  # child events and handoffs
```

`sessions.path` can override the session root. Keep runtime files out of Git.
Do not edit event logs, queues or runtime metadata while a controller is live.
Stop Hatfield before a consistent backup and preserve both session directories
and application state; events alone do not recover all pending work.

If catalog rows are lost but valid numeric session directories remain, startup can
recover basic session entries from events. It cannot recover DB-only renames,
pending questions, child supervision, queues or background records. SQLite WAL
with `synchronous=NORMAL` can lose recent transactions on machine/power failure.

Hatfield compacts its session queue database on healthy shutdown when there is enough
unused space. That does not change `state.sqlite` or conversation history.

Large tool outputs can have different lifetimes:

- `.hatfield/tmp/output-cap/` holds temporary inspection files outside the
  session tree. Controller startup (including resume) and shutdown clear owned
  parent and child files. Notices can outlive the files.
- `runtime/tool-attachments/` under the session or a child artifact directory
  holds files referenced by the transcript. They remain until permanent session
  deletion. Save anything you need independently into a project file.

## Repair safely

`/repair` applies repair; it is not a preview. It may redispatch reconstructable
current work, so first check whether a command or remote tool already performed
its external action. Repair does not roll back effects or promise exactly-once
execution. Restarting a worker alone is not repair of a stranded effect.
On a finished session, `/repair` can retry a currently active manual compaction
or request advancement for an eligible queued message. The normal mailbox
checks still apply; repair does not start a new turn just because the session
has finished.

If the session changes before the request runs, Hatfield refuses the stale
request. Run `/repair` again to check the current session.

While the session waits for subagents, `/repair` cancels those that have not
finished, also one that is still working, and says so. Their calls end as
cancelled. Repair cannot tell a working child from a stranded one, so do not use
it to check on a running subagent.

If a parent repair stops partway through cancelling deferred children, run
`/repair` again. It checks which children still need attention, keeps completed
results and does not launch replacements. Ordinary parent cancellation does not
require this manual retry. If recovery reports missing or corrupt committed
staging, `/repair` cannot reconstruct those bytes. Preserve the session and its
matching application database for investigation.

After an unclean shutdown such as a power loss, a session can fail to open with
"Session history ends with an incomplete record". Run `/repair` in that session.
It saves the incomplete last bytes as `events.jsonl.incomplete-tail-<offset>`,
cuts them from the log and reports how many bytes it cut. It also reports the
last kept sequence, and requests the interrupted work again where repair can
reconstruct it. Then run `/reload` to attach. Damage anywhere other than the end of the log is still refused.

It can also finish a cancellation that never settled, recording unfinished tool
calls as cancelled, and add missing tool results to a malformed finished session.
If a failed run still has a tool call without a result, new messages and shell
commands (`!command`) are refused until `/repair` closes the missing tool result.
If nothing needs repair it reports so and changes nothing.

If an old session still needs a `code_mode` result, use `/repair` in Hatfield
0.3.11 **before upgrading**. That version can finish the turn with an error
result and retire the script. Current versions discard code-mode records on
startup without stopping scripts or deleting files. Do not open the migrated
project database with an older version.

Repair refuses while a response is streaming, refuses unsafe/ambiguous cases and
does not redispatch human-input waits.
Abandoned child waits can be cancelled and settled without launching replacements;
artifacts and completed child results remain. A failed send can be partial: inspect
state before retrying. Do not force recovery by editing queue rows.

Related: [terminal](terminal-usage.md), [compaction](compaction.md),
[human input](human-input.md), [agents](agents.md), [settings](settings.md).
