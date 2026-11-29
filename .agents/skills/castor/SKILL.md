---
name: castor
description: "Use for Castor task discovery, QA, packaging, or task implementation."
license: MIT
metadata:
  author: Hatfield
  version: "1.2"
---

# Castor

- Run `castor list` to discover tasks; use existing tasks from the exact worktree.
- Run all QA through Castor. Load the `testing` skill before test work.
- Castor's compact non-TTY output is built in (`.castor/compact.php`); run tasks as-is, without wrapper environment variables or command-rewriting extensions.
- Before adding or debugging tasks in `castor.php` or `.castor/`, read [the framework reference](references/castor-framework-reference.md).
- Load individual files under `references/upstream/` only when the framework reference does not answer the question.
