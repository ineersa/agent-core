---
builtin: true
description: Set up and use /code-review for main-agent review with a background auditor.
---

# Code review

`/code-review` loads the `code-review` skill into the main agent's turn. Main
reviews the code, including its own work, while one fresh `auditor` checks the
same change independently. Main verifies both sets of findings and reports the
outcome. The command is a shortcut, not a separate review service or approval gate.

## Setup

[Skill discovery](skills.md) makes the bundled skill available automatically.
Install the starter [agents](agents.md) separately, then restart Hatfield:

```bash
hatfield agents:init
```

If any bundled filename exists in `~/.hatfield/agents/`, the command lists the
collisions and installs nothing. Back up customizations before using
`hatfield agents:init --force`: it replaces **all** bundled filenames, not just
`auditor.md`. It does not remove other files. Project definitions can override
user definitions. Check the active `auditor` if its instructions look out of date.

The bundled auditor inherits the session model and thinking level unless you set
`model:` or `thinking:` in its definition. It has `read`, `bash` and three
`websearch` tools for public vendor lookups. Its instructions prohibit writes,
tests, installations and publication. Shell access is not a read-only sandbox;
normal approvals and permissions still apply.

## Request a review

```text
/code-review
/code-review validate PR 42
/code-review review this branch against origin/main, focus on cancellation
```

You can also ask main to use the `code-review` skill directly. The command is
available when the skill is discovered. `--no-skills` hides it unless explicitly
included through `--skills-path`. The built-in command takes precedence over a
same-named prompt template.

A bare request means the current change when clear. Main needs a clean matching
checkout. It pins the repository, base, merge-base and head and reviews the full
committed PR or branch. You can also specify a standalone non-merge commit.
Uncommitted or incremental reviews are unsupported. Main won't stash, reset or
prepare a checkout as part of review.

## What to expect

Main looks for defects, including interactions with unchanged callers, lifecycle
and error paths, wiring and realistic operating conditions. The background auditor
gets the scope and requirements, not the implementation conversation. It checks
explicit rules, existing facilities, contradictory docs and meaningful test gaps.
An audit completion notification does not mean the review is finished.

Keep the checkout unchanged during review. Main checks the revision again and
verifies each claim against the code. The report lists every distinct finding,
including its source, location, impact and outcome: confirmed, refuted, uncertain
or optional. Only confirmed issues call for fixes. Missing evidence, an incomplete
audit or a stale revision prevents a clean conclusion.

Review alone does not authorize fixes, test execution, PR comments, task transitions
or merging. When fixes are authorized, main can address confirmed issues after the
first cycle, validate them and optionally review the full updated change once more.
**Two cycles maximum per task or change**, including retries. If the second cycle
still finds actionable issues or leaves the review unresolved, main stops and asks
you for direction before further fixes or delivery. New commits don't reset the
limit. These are skill instructions, not a runtime counter.
