---
description: Remove junk comments found by /comment-triage, in reviewable batches
argument-hint: "[PR, namespace or path; empty = full scan]"
---

# Comment cleanup

Scope: `$ARGUMENTS`

Remove comments that only repeat the code or tell its history. Leave everything else: type tags, invariants, reasons, and comments that excuse a hack, which mark where the hack is until it is fixed. There is no deletion quota. When unsure, keep the comment.

Resolve the scope:

- **A PR** (number, URL or branch): only comments the PR adds or changes, read at its head.
- **A namespace or path:** the PHP files in it. Resolve a namespace to its directory through the Composer autoload map.
- **Empty:** every git-tracked PHP file, tests and extensions included.

Use the newest `~/.hatfield/reports/comment-triage-*/` report that covers the scope. If none does, read `.hatfield/prompts/comment-triage.md` and run its stages 1 and 2 for this scope first.

Where the changes go:

- **PR scope:** commit to that PR's branch, in a checkout of it. Do not open another PR, and push only if the user asked for it.
- **Namespace, path or full scan:** follow the project's task workflow. Size decides the split, not directories: up to about 500 removed comments per PR, keeping related directories together. Make the first PR a small one of about 100. Continue with the next only after the user has accepted it. Leave migrations alone.

For each batch:

1. Take only its junk entries. Skip any whose comment or surrounding code changed since the analyzed commit.
2. Read each one with its code before removing it. Jev's label makes it a candidate, not a decision. If it tells you anything the code does not, keep it and record the misclassification.
3. Remove the comment. In a docblock, remove only the junk prose and keep every tag line. Delete the block only if nothing is left. Do not reword other comments or touch code.
4. Prove that only comments changed: for every edited file, the `PhpToken` stream without comments and whitespace must match the one before, and so must the list of `@` tag lines.
5. Run `castor cs-check`, `castor phpstan` and `castor dead-code`, then the checks the task workflow requires. Do not regenerate a baseline to get a pass.

Report how many comments were removed and kept, and the misclassification rate. If more than 5% of the candidates turned out to be worth keeping, stop and recalibrate before the next batch.
