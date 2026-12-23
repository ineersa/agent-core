---
description: Classify code comments with Jev, trace hacks they excuse, propose rules (read-only)
argument-hint: "[PR, namespace or path; empty = full scan]"
---

# Comment triage

Scope: `$ARGUMENTS`

Comments here do two jobs. Some carry invariants that agents starting with no memory depend on. Others excuse a hack, and the next agent reads the excuse as permission and copies the hack. This task tells them apart, finds where hacks have spread, and turns repeated ones into rules. It is read-only for the repository: write only to the report directory. Removing junk comments is a separate command, `/comment-triage-clean`.

Resolve the scope:

- **A PR** (number, URL or branch): only comments the PR adds or changes, read at its head.
- **A namespace or path:** the PHP files in it. Resolve a namespace to its directory through the Composer autoload map.
- **Empty:** full scan of every git-tracked PHP file, tests and extensions included.

The scope limits which comments are classified. Tracing spread in stage 4 always searches the whole repository. Cover the whole scope: do not narrow it to one part first, not even to calibrate.

There is no target for how many comments count as junk. A comment nobody is sure about stays.

## 1. Extract

Create `~/.hatfield/reports/comment-triage-<date>/`. Keep scripts, data and the report there, and record the commit you analyzed.

Write a script that uses PHP's tokenizer (`PhpToken`), not regular expressions, over the PHP files in scope. Join consecutive `//` lines into one comment. For a docblock, separate the prose from the `@` tag lines: only the prose is classified. Write one JSON line per comment: stable ID, file, line range, enclosing class and member, comment text, and the code it describes (the member signature plus about 25 following lines, or the surrounding lines for an inline comment, with a marker where the comment sits). Remove other comments from that code, so the model judges only this one.

Settle these in the script, without a model:

- Docblocks with only tags, license headers and tool directives: keep. In PHP the tags are the types.
- Section banners with no other content: junk.
- `@phpstan-ignore` and similar suppressions: list separately with their stated reason. They are suspects for stage 3.

Report the totals, and which non-PHP files in scope were not covered.

## 2. Classify with Jev

Load the `typesafe-ai` skill first and follow it for the request format, question wording and thresholds. Reuse a client from an earlier study if `~/.hatfield/reports/*/` has one (look for `jev.py`), after checking its model name against the live docs. The API key is in the environment as `JEV_API_KEY` or `TYPESAFE_API_KEY`; if it is missing, ask the user to provide it and never print it. Running this template authorizes sending tracked source excerpts from the requested scope to TypeSafe, with credentials redacted. It does not authorize sending anything else.

Jev answers narrow questions about one comment and its code. The script makes the decision. Send one request per comment with one yes/no question (Noul) for each signal:

| Signal | Asks whether the comment |
|---|---|
| `restates_code` | only says what the code already shows |
| `describes_past_change` | tells how the code used to be or what a past task changed |
| `states_constraint` | states a fact or rule a reader could not learn from the code shown, such as ordering, concurrency, lifecycle or external behavior |
| `gives_reason` | explains why the code is written this way |
| `admits_compromise` | presents the code as a workaround, temporary or less than ideal |
| `excuses_timing` | justifies a sleep, timeout, retry or polling delay |
| `excuses_ignored_error` | justifies ignoring or downgrading an error |
| `excuses_compatibility` | says the code supports old data, old callers or a fallback path |
| `excuses_test_only` | says production code exists for tests |
| `cites_precedent` | justifies the code by pointing to another place that does the same |
| `warns_future_editors` | tells editors not to change or remove something, or to keep it in sync |

Combine the answers in this order, with 0.7 as yes and 0.3 as no:

1. **Suspect:** `admits_compromise`, `cites_precedent`, `warns_future_editors` or any `excuses_*` is yes.
2. **Keep:** `states_constraint` or `gives_reason` is yes.
3. **Junk:** `restates_code` or `describes_past_change` is yes, and every other signal is no.
4. **Unsettled:** everything else. Read these yourself or keep them. Never count them as junk.

A failed request is an error to retry or report, not an answer. Send requests concurrently and cache the answers, so a rerun sends only what is missing.

**Calibrate before the run.** Skip this if an earlier report calibrated the same questions on the same Jev model; reuse them and cite its numbers. If the scope has fewer than about 100 comments and there is no such report, skip Jev and classify them yourself with the same signals and order. Otherwise take about 60 comments spread across directories, comment kinds and lengths, tests included when they are in scope. Label them yourself and save the labels before looking at Jev's answers. Report precision and recall for junk and suspect. Junk needs at least 95% precision; for suspect, prefer recall, because stage 3 checks every one. If a question does poorly, fix its wording or the state, then measure on a fresh sample. If junk still misses the bar, say so and treat junk as candidates for a model to read. A small sample contains few suspects, so skim the keep and unsettled comments as well when the scope has fewer than about 1,000, and add the related ones to stage 3. Estimate the cost of the run from the sample's token usage and report it.

## 3. Verify the suspects

Jev sees one comment. It cannot know whether an invariant is real, tested or copied, so a suspect is only a lead.

Set aside mechanical noise, such as generated migration text and test helpers described as being for tests, and report how many. Group the rest by the pattern in the code, not by comment wording. Then have `general-purpose` subagents check the groups, several calls at once, each with its own groups, the report directory and the exact checkout. They are read-only. Tell them which rules below to apply and do not tell them what verdict you expect.

Each suspect gets one verdict, with evidence:

- **Invariant, tested:** names the test that fails if the invariant is broken.
- **Invariant, untested:** states what breaks without it, and the smallest test that would catch that.
- **Hack:** states the root cause, the real fix and its rough size.
- **False alarm:** the comment does not justify anything.

The comment's own claim is not evidence. Check the code, callers, tests and `git log -S` or `git blame`. Existing precedent is not evidence either. If it cannot be settled, say what is missing.

When a comment says two places match, compare both sides in the code; a test of one side proves nothing about the other. Reproduce a suspected bug with a temporary test if that is cheap, following the project's testing rules, and delete the test afterwards.

Save each subagent's report in the report directory. Read the code yourself for every reported hack, and for a sample of the other verdicts. In the report, separate what you confirmed or reproduced from what only a subagent found.

## 4. Trace the spread

For each confirmed hack:

- Search for the code pattern itself, including copies with no comment. Those are the ones nobody can see.
- Use git history to find the first occurrence and the order of the copies.
- Follow every "as in X" chain to its end. State whether the original reason applies to each copy.

Then compare the patterns with the root and nested `AGENTS.md` files and `tools/phpstan/Rules`. For each recurring pattern, choose one:

- **Banned already, still present:** the text rule is not enough. Propose a PHPStan rule, or say why it cannot be detected mechanically.
- **Not banned, detectable:** propose a PHPStan rule, with the code it would flag and its current hit count.
- **Not banned, needs judgment:** propose one sentence for the nearest `AGENTS.md`. Prefer sharpening an existing rule to adding one, since every agent pays to read that file.
- **No rule:** a one-off. Fix it or file it.

A rule needs at least three independent occurrences, or one that already caused a bug. Do not write a rule only because the data suggests a theme.

## 5. Report

Write `REPORT.md` in the report directory. Start it when the first group is verified and add each group as it arrives, so that no finding exists only in the conversation:

1. The main conclusion: is hack spread a real problem here, and where?
2. Counts per class and directory, calibration results, Jev cost.
3. Confirmed hacks, worst first: location, root cause, copies, origin commit, proposed fix.
4. Untested invariants, with the proposed test.
5. Proposed rules, with occurrences and exact wording.
6. Junk per directory with comment and line counts and, for a large scope, a suggested split into cleanup PRs.
7. What was not covered or not settled.

Give the user a short summary with the report path, then stop. Do not edit code, change rules or file issues. Ask which hacks to file, which rules to adopt and whether to run `/comment-triage-clean`.

For a hack the user decides to leave for now, the comment changes from an excuse to a warning once its issue exists: `Known defect, see #N. Do not copy.`
