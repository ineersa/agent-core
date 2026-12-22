# Temporary artifacts

`castor check` and the standalone test tasks (`test`, `test:tui`, `test:controller-replay`, `test:acp-live`, `llm:cassette:record`) allocate one QA run ID of the form `qa-<date>-<time>-<pid>-<hex>` and export it as `HATFIELD_QA_RUN_ID`. Everything disposable lives in one private directory of that run under the system temporary directory; only results stay in the checkout.

| Scope | Location |
|---|---|
| Final results, lane logs, JUnit, coverage, failure diagnostics | `var/reports/<run-id>/` in the checkout |
| Everything disposable: the run directory | `<system temp>/qa-<hex>-<random>.d/`, mode 0700, exported to test subprocesses as `TMPDIR` |
| Isolated HOME | `home/` in the run directory |
| Symfony cache | `cache/` in the run directory |
| SQLite database of the run, with sidecars | `db/` in the run directory |
| PHAR staging while the run builds the PHAR | `source-<hex>/` in the run directory |
| Test fixtures, and one HOME per test process with its own database and cache | `<prefix>-<hex>/` in the run directory |

The report's `.os-temp` file records the run directory. It is short on purpose: Unix socket paths are limited to 107 bytes, so prefer a short `TMPDIR`.

QA tasks and PHAR builds outside a run (`cs-fix`, `phpstan`, `deptrac`, `phar:build` and similar) use one `qa-pid-<pid>-<random>` directory in the system temporary directory and remove it when they exit. A killed one can leave it behind; see [PHAR packaging](phar-packaging.md#staging-directory).

## Temporary directory and overrides

The system temporary directory is `TMPDIR`, or `/tmp`. It may be on disk or RAM-backed, but must exist, be writable and be outside the checkout. Castor stops before starting tests when it has less than 1 GiB free for `castor check`, or 256 MiB for a standalone test task. A full check with cold tool caches peaked at about 700 MiB. It never falls back to the checkout. Avoid locations under `/dev`: the `read` tool rejects them.

Standalone tasks keep caller-provided `HATFIELD_QA_REPORTS_DIR`, `HATFIELD_CACHE_DIR` and `HATFIELD_TEST_DATABASE_PATH`; `castor check` always uses its own. A relative cache path is resolved against the checkout and a relative database path against `var/test/`. These paths are used but never removed. When PHPUnit or `bin/console` runs directly with `APP_ENV=test`, without Castor, the database defaults to `var/test/app_test.sqlite`.

## Cleanup

When the run ends, Castor checks that no processes or tmux sessions tagged with the run ID remain, then writes a `.completed` marker to the report directory. Do not reuse a completed run ID.

Starting a run, completing a run and `castor clean:cleanup` reclaim the recorded run directory of every completed run in this checkout and keep the latest 10 completed report directories regardless of result. A run that was killed, or that failed the leak check, has no marker. Its run directory is reclaimed only when it was recorded in the same pid namespace, its owner pid no longer exists, and no process or tmux session tagged with its ID remains; its report is kept. Anything uncertain is kept: a reused pid, a run started inside or outside a sandbox that the current run is not in, a record that names another checkout, or a symlink. Failing to reclaim another run prints a message and does not fail the current one.

Run directories whose checkout was deleted have no record left. They stay until the system temporary directory is emptied, for example at restart when it is RAM-backed.

ANSI snapshots and failure diagnostics saved by the tmux harness are written to `var/reports/<run-id>/diagnostics/`. Start a run with `HATFIELD_KEEP_TMP=1` to have its whole run directory copied there before it is reclaimed, by whichever run reclaims it; after a full check this can be several hundred MiB.

### Test processes outside a QA run

PHPUnit or ParaTest started directly with `tests/paratest-bootstrap.php`, without `HATFIELD_QA_RUN_ID`, creates one HOME per process: `<system temp>/qa-worker-home-<pid namespace>-<pid>-<hex>/`. ParaTest creates one for its main process and one per worker. The process removes its HOME when it ends, also after failed tests, `--stop-on-failure` or a failed migration.

A killed process cannot clean up. Ctrl+C on ParaTest kills its workers, a crashed worker makes it kill the others, and `exit()` or a fatal error inside a test skips the cleanup. The next PHPUnit or ParaTest run started this way removes such a HOME when it was created in the same pid namespace by the same user, its owner pid no longer exists, and no readable process environment mentions it. Anything uncertain is kept, as are directories without an owner in their name. The leftovers of the last interrupted run therefore stay until the next direct run, or until the system temporary directory is emptied.

## What stays in the checkout

- `var/reports/`: results, as above.
- Reusable tool caches: `var/phpstan/`, `var/phpstan-dead-code/`, `var/symfony-cli/`, `var/symfony-lsp/`, `var/cache/`, `.deptrac.cache` and `.php-cs-fixer.cache`.
- Build outputs under `var/tmp/`, including the PHAR and its session copies.
- Private captures of `llm:cassette:record` in `var/llm-capture-*/`, which are kept for manual promotion.

Background-process artifacts and controller locks under `.hatfield/tmp/controller-locks/` have their own lifecycles and are not cleaned by these tasks.

## One-time review of historical files

1. Earlier versions kept test databases, fixtures and caches in the checkout. Inventory `var/test/`, `var/tmp/` and `.hatfield/cache-*` twice in the intended checkout using metadata only, without following links. Group by producer, count, allocated bytes and modification range. Names, age, matching lock hashes and unchanged snapshots do not prove ownership or inactivity.
2. Leave recorded, completed runs to normal Castor retention. `castor clean:cleanup` affects multiple scopes and reports; it is not a preview or a targeted historical cleanup. Never manufacture completion or allocation records.
3. Consider only exact private test allocations or disposable build staging independently documented by the original producer. Account for the entire SQLite family and any worker lock. Exclude active, shared, unknown or changed resources, links, other checkouts, settings, sessions, queues, logs, diagnostics, user evidence, caches, build outputs and PHAR copies. If proof is missing, retain the whole allocation.
4. Present an exact item list with ownership evidence and estimated reclaimable bytes for separate owner approval. Before any approved removal, pause new work by agreement and immediately recheck checkout, file identities, allocation boundaries and liveness (including open handles, workers, tmux sessions and builds). Skip anything uncertain; never signal processes or tear down sessions. Reinventory and report actual space reclaimed and skipped items.
