---
name: task-workflow
description: Set up task workflow for this project, or plan, implement, validate, and deliver work tracked in GitHub issues.
version: 2.6.1
---

# Task workflow

## Set up this project

For “set up task workflow”, read the mirrored
[project setup guide](README.md#project-setup) beside this installed skill.
The guide and `templates/issue/` assets resolve relative to this skill directory,
regardless of whether the extension package is installed at project or user scope.
In a Claude Code or Antigravity (AGY) plugin install they are in the plugin root,
two directories above this skill; Hatfield commands map to `/task-workflow:tasks-init`
and `/task-workflow:tasks` in Claude Code, or `/tasks-init` and `/tasks` in AGY.
Git and a committed repository are
prerequisites. Inspect instructions, remote/base branch, CI and existing build/test
commands first; propose discovered settings and all three project-owned hooks.
Prepare `.github/ISSUE_TEMPLATE/{feature,bug,experiment}.md` from this skill's
`templates/issue/` defaults, preserving existing customization.
This is agent-guided setup, not automatic file creation by `/tasks-init`.
Preserve existing files/settings. Ask only unresolved product/review/resource-ownership
decisions or required human authorization. Reuse a suitable existing owner field by its exact
`workflow_field` name; otherwise prefer manual creation over broad account scopes.
Leave unrelated fields alone; colors and extra artifacts are not prerequisites.
Commit approved setup in the stable primary checkout, restart Hatfield (in Claude Code
or AGY, reconnect the task-workflow MCP server with `/mcp`) to load it,
then deliberately run `/tasks-init` with an existing ordinary issue for its read-only
capability probe. Setup must not create, migrate or merge real tasks. Report verified
readiness, exact blockers and unrun checks; initialization is not a lifecycle test.

## Plan

For a lead assigning or observing another repository, pass its absolute checkout
path as `project` to `create_task`, `read_task` or `task_list`. The worker in that
project owns transitions and edits; `move_task` and `update_task` reject `project`.
Target settings and recovery records are read only; no target hooks run.
Omitted or null `project` means the session's own project.

Main is the top-level conversation of a pane or terminal session, whether started by a user or a lead. A worker is main for its assigned task.
Only that session's own subagents are barred from task tools, transitions, commits, reviews and PRs.

Main alone manages tasks and transitions using the task tools, not manual status
edits. Workflow is authoritative; native issue closure is not cleanup proof.
Read the selected issue, relevant code, and project instructions.
List tasks only when choosing work or resolving its identity.
If task identity is missing or ambiguous, resolve it rather than guessing.
For a read-only explanation, stop after discussion without issue edits or transitions.
For a new issue, use the matching feature, bug, or experiment template
from the project's `.github/ISSUE_TEMPLATE` directory. Strip frontmatter and
submit the prepared Markdown body, not a template filename.

Keep the issue as the current specification and plan: intended behavior,
acceptance criteria, important decisions, planned tests, and actual QA results.
For bugs, include reproduction, expected and actual behavior, root cause
or a clearly labeled hypothesis, and the fix plan. Update changed understanding
in place. Keep execution logs and agent metadata out of the issue.
An extended linked artifact is optional, not a second copy of the plan.
All templates use the PR lifecycle, including experiments with negative results.

## Implement

Use `move_task` to start work in the task worktree.
Implement directly, resume a relevant child, or optionally use a fresh
`general-purpose` subagent for a large implementation or substantial bounded work.
Give it the exact assignment, checkout, finalized requirements, changes to
preserve, and focused validation to run. Keep one writer per checkout. Children
follow project development/testing rules and report changes, blockers, and
validation. Main alone manages task updates, transitions, other agents, commits,
reviews, and PRs. Workflow hooks own the full validation gate.

Inspect the resulting changes and run useful focused checks.
Update the plan when scope or a consequential decision changes.

## Verify and deliver

When automated code review is requested or required, main loads and follows the
`code-review` skill on the committed change before submission. Honor manual or
skipped review. If the skill is unavailable or review needs escalation, report
that to the user and stop. A task transition is not a review cycle and does not
reset the skill's limit.

Inspect the full change and document actual QA results and remaining gaps.
Use `move_task` for review, completion, and cancellation. These transitions own
project hooks, PR operations, and cleanup. Hooks own the full validation gate;
do not repeat that gate as a separate ceremony. Add the hook's actual outcome to the QA summary.
A passing hook does not imply unrun manual acceptance checks passed.

The shared validate hook runs at review in the task worktree (`HATFIELD_TASK_REASON=review`).
At completion it runs again in the primary checkout (`HATFIELD_TASK_REASON=done`), after merge,
base update, cleanup and verified worktree removal, before remote DONE publication.
Hook cwd applies only to its subprocess, not the agent's cwd. Tool results show
stdout/stderr tails of a failed hook independently (up to the last 2,000 bytes each), not full streamed output.
Failed completion validation retains pending recovery
and does not publish DONE; retry the same finalization, not implementation.

For accepted review feedback, commit the changes in the task worktree,
refresh affected QA results, and resubmit with `move_task` to CODE-REVIEW;
never push review fixes outside the transition. If a transition fails, use its
reported state and next action to recover; never reset unrelated work.

Honor the requested planning-only, implementation-only, or delivery endpoint.
Merge only when authorized and required review is satisfied. Inspect the actual
PR head and review state before accepting a revision, especially on another machine.
Report terminal success only after the transition confirms cleanup, Git worktree
registry removal, directory absence and remote Workflow finalization.
