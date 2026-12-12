---
name: code-review
description: Review a committed PR, branch or commit in main with an independent background audit.
---

# Code review

Main reviews the change and verifies the findings. Honor manual or skipped review
and any tighter user limit. A review request alone authorizes inspection and a
report, not edits, tests, commits, publication, task transitions or merging.

## Pin the change

Resolve the request from the conversation and read-only Git, PR and task metadata.
A bare request means the current change if unambiguous. Ask about missing scope;
never assume the primary checkout or just the tip commit. Establish the actual
repository, clean matching checkout, base ref and its SHA, merge-base and head SHA.
Check current PR identity against the server, not stale tracking refs. For a branch
establish the comparison base explicitly. For a standalone commit use its sole
parent (empty tree for a root); a merge requires an explicit branch comparison.

Inventory the full committed comparison from merge-base to head. Disable external
diff and textconv. Stop on a dirty or mismatched checkout, unresolved pins or a
request for uncommitted or incremental review. Do not prepare a checkout implicitly.
Identify the finalized requirements and applicable project instructions.

## Review while the auditor works

Start one fresh `auditor` via `subagent` with `backgrounded: true`. Give it the
checkout, repository/PR, comparison pins, file inventory, neutral requirements
and relevant project constraints. Share no implementation rationale, suspected
bugs or desired outcome. If unavailable, report the missing audit and explain
`hatfield agents:init`. Do not substitute another agent. Main does the following
work directly, without waiting for the audit or delegating verification.

Review as if someone else wrote the code. Treat your design choices as hypotheses:
what concrete counterexample would show each changed contract is broken? Read every
hunk in context. Follow changed behavior through unchanged callers and consumers.
Prior confidence and passing tests are not evidence that a path is correct.

- Compare actual behavior with requirements. Check boundaries, error propagation,
  trust boundaries, realistic sizes and whether a simpler existing path suffices.
- Trace ownership across cancellation, retries, restart, concurrent work and partial
  failure where relevant. Name the sequence that breaks an invariant.
- Check real entry points, configuration, registrations, packaging and dependency
  behavior. Would the tests fail for the defect you suspect?

Keep working notes private. Record concrete candidates as R1, R2, …, not a trace
of every check. Do not modify the checkout during review. Use the background
completion notice, not polling. On cancellation stop the active audit and review.

## Verify and report

Wait for the audit before concluding. Retrieve omitted output if needed. Recheck
checkout cleanliness, pins and live PR identity before acting or reporting. A
changed target is stale. A missing, failed, cancelled or partial audit is not a
clean review. Preserve available evidence, errors and coverage gaps.

Check every candidate from both sources against the pinned code yourself. Look for
counterevidence: pre-existing behavior, caller guards, unreachable triggers, a rule
exception or a test that already covers the case. Merge duplicates by cause and
remedy, retaining both sources and IDs. Classify each:

- **Confirmed:** introduced defect or applicable violation with concrete evidence.
  Correct severity to reflect actual impact. Only these are actionable.
- **Refuted:** evidence disproves the claim; say why.
- **Uncertain:** name the missing evidence. Do not claim a clean outcome.
- **Optional:** a nonessential improvement, not a blocker or a reason to repeat.

Give the user the full deduplicated list across cycles, not the raw audit or a
checklist. Include cycle and revision, ID/source, location, impact, disposition
and action taken or proposed. For fixes identify the new revision if committed,
actual validation and remaining gaps. Say when a complete review found nothing.

## Two cycles maximum per task or change

Count each attempt, including retries, across commits and task transitions. A
cycle is main's review, one parallel audit and main's verification. After the
first complete cycle, fix confirmed issues only when separately authorized and
validate those fixes. A second full cycle is optional when warranted, not automatic.
Pin the current committed comparison anew. Never retry a cancellation automatically.

**Stop and escalate** to the user if cycle two still finds anything actionable,
or the review remains unresolved. Report what remains and ask for direction before
more fixes or delivery. Never start a third cycle. Focused validation is not a cycle.
