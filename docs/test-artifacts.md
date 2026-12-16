# Temporary artifacts

`castor check` and the standalone test tasks (`test`, `test:tui`, `test:controller-replay`, `test:acp-live`, `llm:cassette:record`) allocate one QA run ID of the form `qa-<date>-<time>-<pid>-<hex>` and export it as `HATFIELD_QA_RUN_ID`. Standalone tasks keep caller-provided report, temporary and cache overrides.

| Scope | Location |
|---|---|
| Reports, logs, coverage, diagnostics | `var/reports/<run-id>/` |
| Project fixtures and isolated HOME | `var/tmp/<run-id>/` (HOME at `qa-home/`; `TestDirectoryIsolation` fixtures beside it) |
| Full-check SQLite database and private worker databases | `var/test/`; allocations recorded in `var/tmp/<run-id>/.sqlite-databases` |
| Symfony cache | `.hatfield/cache-<run-id>/` |
| OS temporary files | `<run-id>-*.d` beneath the system temporary base, outside the checkout; recorded in the report's `.os-temp` and exported as `TMPDIR` to test subprocesses |

When the run ends, Castor checks that no processes or tmux sessions tagged with the run ID remain, then writes a `.completed` marker to the report directory. A leak check failure or SIGKILL leaves the run unmarked; unmarked runs are never reclaimed automatically. Do not reuse a completed run ID.

Completion and `castor clean:cleanup` reclaim the exact temporary, cache and SQLite scopes of every completed run and keep the latest 10 completed report directories regardless of result. Only recorded run databases, their WAL, SHM and journal sidecars and corresponding worker migration locks are reclaimed. Shared standalone databases, unrecorded files and symlinks in `var/test/` are preserved. Active, unmarked or malformed runs, explicit caller overrides, the system temporary base itself and unrelated files stay untouched. Build outputs, PHAR session copies, background-process artifacts and controller locks under `.hatfield/tmp/controller-locks/` have their own lifecycles and are not cleaned by this task.

ANSI snapshots and failure diagnostics saved by the tmux harness are written to `var/reports/<run-id>/diagnostics/`. Set `HATFIELD_KEEP_TMP=1` to copy both temporary scopes there before they are reclaimed.

## One-time review of historical files

1. Inventory `var/test/` and `var/tmp/` twice in the intended checkout using metadata only, without following links. Group by producer, count, allocated bytes and modification range. Names, age, matching lock hashes and unchanged snapshots do not prove ownership or inactivity.
2. Leave recorded, completed runs to normal Castor retention. `castor clean:cleanup` affects multiple scopes and reports; it is not a preview or a targeted historical cleanup. Never manufacture completion or allocation records.
3. Consider only exact private test allocations or disposable build staging independently documented by the original producer. Account for the entire SQLite family and any worker lock. Exclude active, shared, unknown or changed resources, links, other checkouts, settings, sessions, queues, logs, diagnostics, user evidence, caches, build outputs and PHAR copies. If proof is missing, retain the whole allocation.
4. Present an exact item list with ownership evidence and estimated reclaimable bytes for separate owner approval. Before any approved removal, pause new work by agreement and immediately recheck checkout, file identities, allocation boundaries and liveness (including open handles, workers, tmux sessions and builds). Skip anything uncertain; never signal processes or tear down sessions. Reinventory and report actual space reclaimed and skipped items.
