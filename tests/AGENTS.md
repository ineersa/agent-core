# Tests

- Load `.agents/skills/testing/SKILL.md` before writing, reviewing, debugging, or running tests.
- Keep one test file per production class. Put shared helpers under `tests/*/Support/`.
- Before adding fixtures or doubles, read the testing skill's `references/helpers.md`; reuse existing isolation, bus, logger, and kernel helpers.
- For controller or TUI process tests, read `references/e2e.md` in that skill before changing the harness.
- Never read or write real project sessions from tests; isolate them in owned temporary directories allocated by `tests/CodingAgent/Support/TestDirectoryIsolation` (they live in the QA run's private system temporary directory; see `docs/test-artifacts.md`).
- `castor phpstan:tests` (also part of `castor check`) analyses tests and rejects new sleeps (`hatfield.testSleep`), clock reads (`hatfield.testClock`) and real processes (`hatfield.testProcess`), as well as ignore comments for them. A new baseline entry for these three identifiers needs the owner's approval; never regenerate `phpstan.tests-baseline.neon` to get past a report.
