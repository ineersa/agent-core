# GitHub task workflow

GitHub issues hold specifications, plans, decisions, tests and QA results.
The single-select **Workflow** field is authoritative: `TODO`,
`IN-PROGRESS`, `CODE-REVIEW`, `DONE`, `CANCELLED`. Open/closed state does not prove
local cleanup. There is no separate task repository, owner record, work log,
reviewer form, mandatory artifact or ARCHIVE status.

Authenticated `gh` handles GitHub operations; linked branches/PRs identify work
independently of mutable titles. Local ownership/recovery checkpoints in the Git
common directory are shared by worktrees, not a task store.

## Project setup

After installing/enabling the extension, ask **“set up task workflow”** or follow
the steps below. The bundled skill works before repository configuration; task
tools/commands require a configured `repository`. Setup must not create, migrate,
transition or merge production tasks.

### 1. Inspect the project and prerequisites

Require Git, a committed primary checkout, a GitHub repository/remote and current
`gh` with issue-artifact support, authenticated for the correct host. Inspect the
remote, base branch, project instructions, CI, dependency, build and test commands
before proposing settings/scripts; do not assume a language, package manager or
validation command.

Preserve settings, templates and hooks. Establish task-local resource needs and
cleanup ownership. Ask only unresolved product/review/ownership or authorization
questions, not observable checkout facts. Keep credentials in `gh`, never settings
or scripts.

### 2. Prepare owner-level GitHub issue fields and permissions

Use the personal/organization repository owner's **issue fields**, not Projects
fields or labels. Default: single-select `Workflow` with exactly the five options
listed above. Reuse a suitable existing field (e.g. `Hatfield Status`) by setting
`workflow_field` to its exact name; do not rename or duplicate it. Leave unrelated
fields (Priority, Effort, dates, etc.) untouched.

Colors are cosmetic; choose available colors without asking. Issue types are
optional and independent: keep existing Task/Bug/Feature types; do not recreate
them or add Experiment for a Markdown template. Templates structure bodies, not
statuses/types. Optionally pin Workflow in the issue UI, even on untyped issues;
runtime correctness does not require pinning.

Manual setup is often the least-privilege route:

- **Personal account:** avatar → **Settings** → **Planning** → **Issue fields** →
  **New field**. Create Workflow as single-select and add all five options.
- **Organization:** organization **Settings** → **Planning** → **Issue fields**;
  an authorized organization administrator can create the same field/options.

See GitHub's [personal account UI announcement](https://github.blog/changelog/2026-11-11-issue-types-and-fields-are-available-for-personal-accounts).
Do not replace unrelated options or reset values on existing issues.

Classic OAuth personal-owner **definition reads** require `read:user`; definition
writes require `user`. Organization definitions need corresponding organization
permissions. Per-issue Workflow writes, issue edits and artifacts need their
repository/API permissions, not owner-definition write access when the complete
field exists. See the
[personal issue-field API permissions](https://docs.github.com/en/rest/users/issue-fields).
Never automatically refresh credentials or broaden scopes. Explain missing
permissions and manual setup, then obtain authorization for credential changes.
Manual setup still requires readable definitions and normal repository permissions.

### 3. Configure the project, preserving existing settings

Merge this example into the project's `.hatfield/settings.yaml`; do not replace
the whole file. Values and timeouts are project choices, not universal defaults:

```yaml
extensions:
  enabled:
    - Ineersa\HatfieldExt\TaskWorkflow\TaskWorkflowExtension
  settings:
    task_workflow:
      repository: owner/repository  # [HOST/]OWNER/REPO
      remote: origin
      base_branch: main
      worktree_root: ../project-worktrees
      workflow_field: Workflow
      merge_method: merge            # merge, squash, rebase
      hooks:
        setup:
          script: .hatfield/task-hooks/setup.sh
          timeout_seconds: 900
        validate:
          script: .hatfield/task-hooks/validate.sh
          timeout_seconds: 1800
        cleanup:
          script: .hatfield/task-hooks/cleanup.sh
          timeout_seconds: 300
```

`repository` is the explicit GitHub identity; `remote` is the existing Git remote,
`base_branch` the intended PR target, and `merge_method` must respect project
review/merge policy. Relative `worktree_root` and hook paths resolve from the
**primary Git checkout**, not a task worktree. There is no automatic task-root
discovery or filesystem task-store fallback.

### 4. Prepare all three project-owned Bash hooks

Inspect and reuse the project's established commands. Commit scripts at the
configured paths, each with a positive `timeout_seconds`:

| Hook | Project responsibility |
| --- | --- |
| `setup` | Install/provision dependencies and uniquely owned task-local resources. |
| `validate` | Run established checks at review for the committed revision and at completion for the merged base in the primary checkout; propagate failures. Never substitute a no-op for validation. |
| `cleanup` | Remove **only resources owned by this task**. Be idempotent and handle partial setup, never-started setup and a missing task directory. |

An explicit `exit 0` setup or cleanup script is acceptable when that phase has
nothing to do. Do not remove shared databases, containers, caches or other
checkouts just because they exist. Use the stable task resource ID/data directory
for ownership where needed. Hooks must not merge PRs, update Workflow or remove
Git worktrees; Hatfield owns those operations.

See the [hook contract](#hook-contract) for timeouts, cwd, script source and the
complete environment, including `HATFIELD_PROJECT_ROOT`, `HATFIELD_TASK_WORKTREE`,
`HATFIELD_TASK_RESOURCE_ID` and persistent `HATFIELD_TASK_DATA_DIR`. Quote these
as data; never interpolate issue text into executable shell source. Design cleanup
before provisioning resources, not after a task fails.

### 5. Prepare shared Markdown issue templates

During agent-guided setup, prepare the project's `.github/ISSUE_TEMPLATE/feature.md`,
`bug.md` and `experiment.md` from this package's defaults in
[`templates/issue/`](templates/issue/). Copy missing files; inspect and merge useful
body structure into existing files without overwriting customization. These defaults
ship with the extension, so no Agent Core checkout is needed. `/tasks-init` does
not create or replace template files. These are ordinary Markdown templates with `name` and `about`
YAML frontmatter, shared by the GitHub issue chooser and Hatfield. They are not
issue forms, and the extension does not require fixed headings. Keep them short:

| Template | Useful prepared-body content |
| --- | --- |
| Feature | Intended result, scope, acceptance criteria, approach/decisions, test plan, actual QA (initially not run). |
| Bug | Expected/actual behavior, reproduction/evidence, known root cause or labeled uncertainty, fix plan, tests and actual QA. |
| Experiment | Question/hypothesis, bounded method, success/stop criteria, planned verification and findings/actual QA. |

Fill the selected template and submit its prepared Markdown body to `create_task`,
not a filename. Strip frontmatter; do not combine `gh issue create --template`
with `--body-file`. Do not create unnecessary plan artifacts or cosmetic metadata.

All templates use the PR lifecycle. An experiment can finish with reviewed
findings or a negative result; an unknown bug root cause is valid at creation.
Result-only investigations without a PR are not a completion path in this version.

### 6. Commit, reload and deliberately initialize

Commit settings, scripts and templates to the primary checkout. GitHub's issue
chooser reads templates from the default branch. Restart Hatfield after
extension changes and start a fresh host to reload config (`/new` does not
reload extension PHP classes).

Whether installed at project or user scope, registration mirrors the canonical
skill, this `README.md` and `templates/issue/` into the primary checkout's
`.hatfield/skills/task-workflow/` (linked relatively, version published last,
same-version local edits preserved). Edit package assets to change bundled
guidance. The extension registers that primary skill directory before the
unconfigured return so linked worktrees discover setup; existing versioned
task-workflow copies in the current worktree are refreshed while unversioned
copies are untouched.

With permission to initialize, run **`/tasks-init`**. It checks CLI/artifact
capabilities, resolves owner-scoped Workflow identities and can create missing
field definitions/options without altering unrelated config (reusing manually
created options). Listing/reading never initializes definitions or runs scripts.

Initialization needs an **existing ordinary issue** (not a PR) for a read-only
artifact endpoint probe. If none exists, report the prerequisite and defer;
never create a dummy issue or silently fall back locally. `/tasks-init` does not
prove hooks, PR merge or cleanup—exercise live lifecycles only in an explicitly
authorized disposable integration repository.

### Readiness checklist

- Git primary checkout, repository/remote, base branch and `gh` host/auth inspected.
- Owner-level Workflow field and all five option names readable; repository
  permissions available or manual authorization steps clearly listed.
- Existing settings preserved; all three scripts and shared templates prepared and
  committed in the stable checkout.
- Validation uses the project's real checks; cleanup ownership and idempotence
  understood; hook cwd/environment/timeouts reviewed.
- Fresh host loaded configuration; `/tasks-init` outcome or exact blocker
  recorded. State separately which checks ran and which remain unrun. Do not
  claim end-to-end readiness from fixture tests or initialization.

## Current content, not a diary

Keep intended behavior, scope, acceptance criteria, approach, consequential
decisions with rationale, planned tests and actual QA in the issue body. Update
changed understanding in place. For bugs include expected/actual behavior,
reproduction, evidence-based root cause or labeled uncertainty, and the fix plan.
Use comments for intentional discussion; fold accepted conclusions into the body.
Keep small tasks concise. A linked artifact is optional extended design/research,
not another mandatory copy of the plan. Artifacts are addressed by per-issue
number or canonical URL, never by ambiguous display name.

QA states what actually ran and remaining gaps. Unrun checks stay unrun; a passing
hook does not imply manual acceptance checks happened. There is no machine-readable
QA-report object or permanent task-level validation-passed flag.

## Tools and commands

- `create_task(title, body, project?)`: Markdown to a TODO issue; strips frontmatter.
  Failed publication identifies the issue for recovery.
- `read_task(task, artifact?, project?)`: current issue, development links and local
  recovery by issue number/URL; `artifact` adds that document.
- `task_list(status?, page?, per_page?, project?)`: defaults to active Workflow,
  including closed issues. Server-side field-ID filters paginate each status
  independently (100 rows/page, 20 pages max), without history scans.
  Local workspaces are separately bounded, regardless of remote status edits.
- `update_task(task, title?, body?, artifact?, comment?)`: edit current issue or
  explicitly selected artifact; optionally add intentional discussion. Does not
  change Workflow. No agent metadata, PR mirrors, summary/validation appenders
  or work-log arguments exist.
- `move_task(task, to, from?, adopt?, pr?, branch?, accepted_head?, pr_title?, pr_body?)`:
  transitions own hooks, Git/PR operations and recovery. `from` guards expected
  source Workflow. `to: "TODO", adopt: true` tracks an issue without starting work
  or reopening it. On TODO it is a no-op.
  Select ambiguous native PR/branch relationships explicitly. `accepted_head`
  identifies the inspected/reviewed completion revision, required without a local
  submitted-SHA checkpoint. It is not merge authorization or a review bypass.

Leads use `project` (absolute checkout/subdirectory) in either host for another
project's primary settings and read-only recovery; only read-only Git discovery.
Move/update reject it: workers own edits/transitions. Omitted/null means local.
Keep PHP temp files outside target checkouts and separate Git common directories;
the latter are unguarded.

`/tasks`, `/tasks-todo`, `/tasks-in-progress`, `/tasks-code-review`, `/tasks-done`
accept an optional page. Native closure with active Workflow is displayed as
awaiting finalization. `/tasks-init` is deliberate project initialization.
The skill covers planning through completion; no separate task prompts needed.
Main is the top-level conversation of a pane or terminal session, whether started by a user or a lead. A worker is main for its assigned task.
Only that session's own subagents are barred from task tools, transitions, commits, reviews and PRs.
One writer per checkout. Hooks own the validation gate; honor the requested
endpoint and project review. Never infer merge authorization.

## Transition order

| Transition | Behavior |
| --- | --- |
| TODO → IN-PROGRESS | Recover/create native `task/issue-N`, record owned path, create workspace, setup, publish last |
| IN-PROGRESS → IN-PROGRESS | Resume this machine's workspace; reuse completed setup |
| CODE-REVIEW → IN-PROGRESS | Return for changes using native PR head/base; provision/setup only if needed |
| IN-PROGRESS or CODE-REVIEW → CODE-REVIEW | Require committed clean workspace, validate actual SHA, recheck HEAD/cleanliness, push without force, verify remote and PR SHA, publish last |
| CODE-REVIEW → DONE | Clean primary checkout on base before merge, protected GitHub merge/head guard, require confirmed MERGED, fast-forward actual merged base, cleanup, verified removal, validate merged base in primary checkout, close completed, publish last |
| TODO / IN-PROGRESS / CODE-REVIEW → CANCELLED | Reject merged PR, close/verify unmerged PR, cleanup even if never started, verified removal, recheck PR, close not planned, publish last |
| DONE → DONE / CANCELLED → CANCELLED | Reconcile unfinished local/remote finalization rather than returning early |

Other transitions are rejected. An active task without its pushed native branch
cannot be "resumed" by making a new branch from base. PR relationships replace
linked-branch relationships after PR creation; closed/merged native PR references
are paginated explicitly. Query failure is never interpreted as no match.

Review validates the submitted SHA. Hook failure or interruption, a changed HEAD
or a dirty worktree blocks advancement. Commit formatter changes and revalidate.
Successful push/PR effects are reconciled after uncertain errors.

Both hosts retry new PR issue links for 15s. Missing links report the PR to retry;
identity checks stay strict.

Completion uses `gh pr merge --match-head-commit` and the configured merge method,
never `--admin`, local remerging, force push or `--delete-branch`; repository
protections still apply. An enabled auto-merge or queued merge is pending and
retains the workspace. Squash/rebase completion updates from the actual merged
base, not the old implementation branch. Remote DONE finalization is published
only after completion validation passes; a failure stays recoverable (see
[Deletion and recovery](#deletion-and-recovery)).

## Hook contract

Scripts are invoked as `bash --noprofile --norc /absolute/script`, noninteractively
through the existing cancellable execution interface. Inherited `BASH_ENV` is
neutralized. No issue content, branch or path is interpolated into shell source.
Setup (`HATFIELD_TASK_REASON=start`)
and pre-review validation (`HATFIELD_TASK_REASON=review`) run with the task workspace as subprocess cwd.
Cleanup runs in the primary checkout, including missing-worktree recovery; validate
at completion (`HATFIELD_TASK_REASON=done`) also runs there, after merge/base update,
cleanup and verified removal. These are subprocess cwd choices, not a change to
the agent's cwd. No new hook or settings are required. Hook updates must remain
compatible with active workspaces; scripts are not snapshotted.

| Environment variable | Meaning |
| --- | --- |
| `HATFIELD_PROJECT_ROOT` | Stable primary checkout, source of scripts/config |
| `HATFIELD_TASK_REPOSITORY` | Explicit GitHub identity |
| `HATFIELD_TASK_NUMBER`, `HATFIELD_TASK_URL` | Stable issue identity |
| `HATFIELD_TASK_BRANCH`, `HATFIELD_TASK_BASE_BRANCH` | Implementation/target branches |
| `HATFIELD_TASK_WORKTREE` | Owned path, empty if never provisioned |
| `HATFIELD_TASK_WORKTREE_EXISTS` | Current directory existence: `1`/`0` |
| `HATFIELD_TASK_SETUP_ATTEMPTED` | Provisioning started: `1`/`0` |
| `HATFIELD_TASK_REASON` | `start`, `review`, `done`, `cancel` |
| `HATFIELD_TASK_RESOURCE_ID` | Unique stable local resource name across retries |
| `HATFIELD_TASK_DATA_DIR` | Persistent hook-owned data outside task workspace |

Only exit zero succeeds. Output saying "passed" does not override failure.
Timeouts honor both project and enclosing invocation budgets; destructive steps
wait for hook termination. Setup/cleanup tolerate retries and partial provisioning.
A crash can make hook outcome uncertain: exactly-once execution is not promised.
Never-started cancellation passes an empty worktree and setup-attempted `0`;
cleanup normally does nothing. Retained hook data allows cleanup after a task
directory disappears. It is deleted only after confirmed remote finalization.

Hooks own generated files/project resources. Failed-hook diagnostics visible to
the model in tool results retain stdout and stderr tails independently, up to the
last 2,000 bytes each; they are not full streamed hook output, and noisy stdout
cannot displace stderr. Diagnostics are not automatically appended to issues.
Dependency provisioning, editor setup and validation commands belong to the
project's scripts, not the reusable extension.

## Deletion and recovery

After cleanup exits zero, ordinary **non-forced** `git worktree remove` must
succeed and both exact-path postconditions must hold:

1. No entry in `git worktree list --porcelain -z` for the expected repository.
2. No filesystem entry, including a dangling symlink or unexpected replacement.

A registered missing directory still requires targeted removal. A present
unregistered directory is preserved as a mismatch. No global prune, forced
removal, `rm -rf` fallback, automatic stash or branch deletion is performed.
Cleanliness is checked again after cleanup; DONE also guards the local committed
HEAD against the confirmed merged PR head. Cancellation retains branch/commits.
Primary/unrelated workspaces are never removal targets.

A successful merge is not rolled back when cleanup or completion validation fails. Retain active Workflow
and machine recovery until finalization succeeds, even if GitHub auto-closed the
issue. Cleanup invalidates setup first, so partial teardown cannot be silently
resumed as implementation. Retry a pending terminal operation as the same
finalization. A verified concurrent merge during cancellation requires explicit
DONE reconciliation with cleanup evaluated for the new reason.

Checkpoints are atomic JSON under the Git common directory's `hatfield/tasks/`,
keyed by host/repository and issue. They track machine-local ownership and pending
recovery, not a task store; GitHub remains authoritative.
Every `move_task` transition callback takes a shared Git-common primary lock before
its issue lock, serializing transitions across linked worktrees through primary
updates and completion validation. This is cooperative local locking, not
distributed ownership across independent clones. One orchestrator writes a task. Re-read before
publication; stale-read detection is not an atomic compare-and-set guarantee.
External status/closure edits never execute hooks. Conflicting already-closed
issue reasons prevent terminal publication; do not pretend closing again changed
GitHub's reason. After verified removal, retries never recreate workspaces or
merge again. Subsequent execution must use the returned primary checkout rather
than a removed directory.

## Claude Code and Antigravity (AGY) plugins

The same package is a Claude Code plugin (`.claude-plugin/plugin.json`) and a
native Google Antigravity (`agy`) plugin (`plugin.json`, `mcp_config.json`,
`skills/`). Both share `.hatfield/settings.yaml` (user `~/.hatfield/settings.yaml`
< project), hooks, templates, GitHub Workflow field and Git-common checkpoints
with Hatfield, so any of the three agents can continue a task another started.

Claude Code:

```text
/plugin marketplace add ineersa/agent-core
/plugin install task-workflow@hatfield
```

Antigravity (`agy`) — install from GitHub or register in
`~/.gemini/config/plugins.json` (`.claude-plugin/marketplace.json` is Claude-only):

```sh
agy plugin install https://github.com/ineersa/agent-core/tree/main/.hatfield/extensions/task-workflow
# or: agy plugin install https://github.com/ineersa/hatfield-ext-task-workflow
```

Requires `php` (8.3+), `composer` and authenticated `gh` on `PATH`. First start
per plugin version installs Composer deps into `CLAUDE_PLUGIN_DATA` /
`PLUGIN_DATA` (or `ANTIGRAVITY_APP_DATA_DIR/plugin-data/task-workflow` for
workspace-local AGY plugins). Reconnect with `/mcp` after timeouts or config
edits.

- Tools: `task_list`, `create_task`, `read_task`, `update_task`, `move_task`,
  `run_command` over stdio MCP (4h call timeout; Esc does not stop running hooks).
- Commands: `/task-workflow:tasks`, `/task-workflow:tasks-init` (Claude Code);
  `/tasks [todo|in-progress|code-review|done] [page]`, `/tasks-init` (AGY).
- Skill: bundled `task-workflow` skill (enforces subagent restrictions since MCP
  cannot distinguish main from subagents); setup guide and templates live at the
  plugin root.
- AGY cwd: AGY launches plugin servers with `cwd=PLUGIN_ROOT`, so the launcher
  resolves the project from inherited `PWD` (or `--project-dir`). Start `agy` in
  a Git checkout; non-Git dirs connect with zero tools and setup instructions.

### Permissions

**Claude Code auto mode** (`~/.claude/settings.json`; omit `create_task` to
approve new issues; always edit issues via `update_task`, not `gh issue edit`):

```json
{
  "permissions": {
    "allow": [
      "mcp__plugin_task-workflow_task-workflow__move_task",
      "mcp__plugin_task-workflow_task-workflow__update_task",
      "mcp__plugin_task-workflow_task-workflow__read_task",
      "mcp__plugin_task-workflow_task-workflow__create_task"
    ]
  },
  "autoMode": {
    "environment": [
      "**Task tracker (any repository using the task-workflow plugin)**: its GitHub issues are the task tracker. Reading, creating and editing issues (title, body, comments) and running workflow transitions through the task-workflow tools are routine; the issue body is rewritten on purpose to keep the specification, decisions and QA current"
    ]
  }
}
```

**Antigravity (`agy`)** (`~/.gemini/antigravity-cli/settings.json` or
`/permissions`; plugin server prefix is `task-workflow_task-workflow`):

```json
{
  "permissions": {
    "allow": [
      "mcp(task-workflow_task-workflow/task_list)",
      "mcp(task-workflow_task-workflow/read_task)",
      "mcp(task-workflow_task-workflow/update_task)",
      "mcp(task-workflow_task-workflow/move_task)",
      "mcp(task-workflow_task-workflow/create_task)",
      "mcp(task-workflow_task-workflow/run_command)"
    ]
  }
}
```

## Cutover and integration

Finish legacy active tasks before switching an existing project. Import outstanding
TODO requirements, current plans, useful decisions and QA into GitHub. Keep the
old repository as read-only history and old-path-to-issue mappings only in one-off
migration output, never the new runtime. Configure/test hooks and templates once.
A dedicated integration repository, not production history, must exercise the live
lifecycle and failure paths before cutover. Fixture tests are not live GitHub proof.
