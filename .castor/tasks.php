<?php

declare(strict_types=1);

/**
 * QA orchestration: the `check` command and its direct helpers.
 *
 * QA gate lanes run concurrently (proc_open).  All test lanes run offline with respect to model providers.
 *
 * Lanes (typical shell timeouts):
 *   deptrac (30s), test ParaTest (120s), test:controller-replay (150s),
 *   test:tui (210s), phpstan (90s), lsp:check (110s),
 *   dead-code (150s), cs-check (30s), docs:validate (30s).
 *   Absolute castor check wall clock: castor_test_runner_max_seconds() (210s)
 *   from check() entry — lock wait, QA init, preflight, lanes, and finalizers
 *   all consume the same budget. Per-lane Castor hard timeouts and preflight
 *   subprocesses are clamped to remaining wall (no pad past 210s).
 *   No PHAR in the gate.
 *
 * Budget for test:controller-replay (75s → 90s → 120s → 150s): sequential
 * controller-subprocess cases (protocol and headless process proofs) each
 * spawn controller + messenger consumers. E2E teardown is
 * SIGTERM → 0.05s grace → SIGKILL (deterministic reaping; production
 * ConsumerSupervisor grace is separate). Lane budget history: prior suites
 * needed raises under concurrent castor-check contention (GNU timeout 124);
 * 150s keeps load/teardown headroom without masking a true hang. Individual
 * fixture waits remain fixture-local; Castor lane hard-stop is the shell
 * budget clamped to remaining wall (no +15s pad). Do not treat exact case
 * counts in older comments as current — count the `controller-replay` group.
 *
 * Budget for test ParaTest (120s): the unit lane runs with 4 workers beside
 * the other lanes. Keep expensive integration coverage focused and prove
 * component behavior without kernel boots so the suite fits this budget.
 * The timeout is clamped to remaining wall like every lane.
 *
 * Budget for test:tui (120s → 180s → 210s): the replay TUI lane uses ParaTest
 * (default 2 workers under check). Healthy gate runs used to sit near the old
 * 120s shell budget under concurrent lane contention and risked GNU timeout
 * killing ParaTest before PHPUnit tearDown; 210s is the current shell cap
 * clamped to remaining wall. Exact TUI case counts change with suite cleanup —
 * count the `tui-e2e-replay` group rather than baking a number here.
 *
 * =========================================================================
 * This file was split from the former monolithic .castor/tasks.php.
 * See the sibling files for:
 *   helpers.php  — CastorTasks namespace (PHAR, QA isolation, reports)
 *   shared.php   — widely-used global helpers (fail_quality, etc.)
 *   process.php  — process management (run_commands_parallel, session
 *                   cleanup, timeout-hardstop smoke proof)
 *   phpunit.php  — PHPUnit tasks (test, ParaTest, sequential builders)
 *   e2e.php      — E2E tasks (test:tui, test:tui-update,
 *                   test:controller-replay)
 *   phar.php     — PHAR packaging tasks
 *   tools.php    — static analysis and code-style tasks
 *   run.php      — agent runtime launchers
 *   cleanup.php  — artifact cleanup
 *   env.php      — diagnostics and Datadog tasks
 * =========================================================================
 */

use Castor\Attribute\AsTask;
use Symfony\Component\Lock\LockInterface;

use function CastorTasks\acquire_castor_check_lock;
use function CastorTasks\assert_castor_check_lane_artifacts_integrity;
use function CastorTasks\assert_castor_check_run_no_process_leaks;
use function CastorTasks\castor_check_lane_spawn;
use function CastorTasks\castor_check_lock_enabled;
use function CastorTasks\castor_check_lock_handle;
use function CastorTasks\castor_cli_executable;
use function CastorTasks\ensure_castor_only_stub;
use function CastorTasks\finalize_qa_run_tui_tmux_sessions;
use function CastorTasks\initialize_qa_check_run;
use function CastorTasks\project_root_dir;
use function CastorTasks\release_castor_check_lock;
use function CastorTasks\report_path;
use function CastorTasks\run_quiet_command;
use function CastorTasks\update_castor_check_lock_meta_qa_run_id;

require_once __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/shared.php';
require_once __DIR__.'/env.php';
// The following files are loaded by import() ordering in castor.php
// before this file; their global functions are already available.

// ─── Quality gate ─────────────────────────────────────────────────

/**
 * Run full QA gate.
 *
 * All lanes run without live model providers.
 *
 * Concurrent `castor check` invocations for the same git repository (including sibling
 * worktrees) queue on a shared Symfony Lock (CastorCheckLockStore) outside the worktree; only the check
 * and its lane leaders hold it, never what a lane starts. Lanes run concurrently as external subprocesses (via proc_open)
 * so they do not share memory with the Castor PHAR.  Each lane's
 * output is captured to var/reports/check-<step>.log.
 */
#[AsTask(description: 'Run full QA gate (no live model providers)')]
function check(): void
{
    $root = (false !== ($_rp = realpath(__DIR__.'/..')) ? $_rp : __DIR__.'/..');
    // Absolute 210s wall starts at task entry — before lock wait and QA init.
    $checkStartedAt = hrtime(true) / 1e9;
    $checkWallDeadline = $checkStartedAt + castor_test_runner_max_seconds();
    /** @var LockInterface|null $checkLock */
    $checkLock = null;

    try {
        if (castor_check_lock_enabled()) {
            $checkLock = acquire_castor_check_lock($root, $checkWallDeadline);
        }

        castor_check_fail_if_wall_exceeded($checkWallDeadline, 'before QA run initialization');

        $qaRunId = initialize_qa_check_run();
        if (null !== $checkLock) {
            update_castor_check_lock_meta_qa_run_id($root, $qaRunId);
        }
        echo 'QA run: '.$qaRunId."\n";

        _run_castor_check_body($root, $qaRunId, $checkWallDeadline, $checkStartedAt);
    } finally {
        if (null !== $checkLock) {
            release_castor_check_lock($checkLock, $root);
        }
    }
}

/**
 * Fail when the absolute castor check wall has already elapsed.
 */
function castor_check_fail_if_wall_exceeded(float $checkWallDeadline, string $when): void
{
    $remaining = $checkWallDeadline - (hrtime(true) / 1e9);
    if ($remaining <= 0) {
        fail_quality(sprintf(
            'castor check exceeded absolute wall clock of %ds %s',
            castor_test_runner_max_seconds(),
            $when,
        ));
    }
}

/**
 * Whole seconds of remaining absolute wall (minimum 1 when still inside budget).
 */
function castor_check_remaining_wall_seconds(float $checkWallDeadline): int
{
    $remaining = $checkWallDeadline - (hrtime(true) / 1e9);
    if ($remaining <= 0) {
        return 0;
    }

    return max(1, min(castor_test_runner_max_seconds(), (int) floor($remaining)));
}

/**
 * Execute the QA gate after optional per-checkout lock and QA run initialization.
 *
 * @param float $checkWallDeadline absolute hrtime-seconds deadline from check() entry
 */
function _run_castor_check_body(string $root, string $qaRunId, float $checkWallDeadline, float $checkStartedAt): void
{
    castor_check_fail_if_wall_exceeded($checkWallDeadline, 'during QA setup');

    // No PHAR ensure — the deterministic controller-replay and TUI
    // replay lanes use source bin/console with APP_ENV=test, which
    // requires autoload-dev paths not bundled in the PHAR.
    $phpBin = \PHP_BINARY;
    $castorBin = castor_cli_executable();
    if (null === $castorBin) {
        fail_quality('castor CLI executable not found; required for the docs:validate check lane');
    }
    $strictFlags = phpunit_strict_issue_flags();
    $llmFlags = ' --colors=never --no-progress';
    // The phpstan lane runs PHPStan directly, so write its Castor-only stub here;
    // the dead-code lane runs `castor dead-code`, which writes its own copy.
    try {
        ensure_castor_only_stub($root.'/var/phpstan');
    } catch (Throwable $e) {
        fail_quality($e->getMessage());
    }

    // Each lane is a shell command that runs the underlying tool
    // directly — not through a Castor task closure — to stay safe
    // inside the Castor PHAR (no pcntl_fork shared-memory issues).
    //
    // lsp:check and docs:validate reuse their dedicated Castor tasks.
    $allCheckCommands = [
        'deptrac' => [
            'cmd' => timeout_check_command(
                qa_check_run_env_command().' '.$phpBin.' vendor/bin/deptrac --config-file=depfile.yaml --no-progress --no-ansi'
                    .' --formatter=json',
                30,
            ),
        ],
        'test' => [
            'cmd' => timeout_check_command(
                // ParaTest unit/integration; PHAR excluded (opt-in, not part of deterministic gate).
                build_check_paratest_command(),
                120,
            ),
        ],
        'test:controller-replay' => [
            'cmd' => timeout_check_command(
                qa_check_run_env_command().' APP_ENV=test '.$phpBin.' vendor/bin/phpunit'
                    .' --group=controller-replay'
                    .' '.$strictFlags.$llmFlags
                    .' --log-junit='.report_path('phpunit-controller-replay.junit.xml'),
                150,
            ),
        ],
        'test:tui' => [
            'cmd' => timeout_check_command(
                build_test_tui_phpunit_command(null),
                castor_test_runner_max_seconds(),
            ),
        ],
        'phpstan' => [
            'cmd' => timeout_check_command(
                qa_check_run_env_command().' '.$phpBin.' vendor/bin/phpstan analyse -c phpstan.dist.neon --no-progress'
                    .' --error-format=json --no-ansi',
                90,
            ),
        ],
        'lsp:check' => [
            'cmd' => timeout_check_command(
                qa_check_run_env_command().' '.escapeshellarg($castorBin).' lsp:check',
                110,
            ),
        ],
        'dead-code' => [
            'cmd' => timeout_check_command(
                // Shared warmup pins HATFIELD_CACHE_DIR under var/phpstan-dead-code/
                // then analyses with the dedicated ShipMonk config.
                qa_check_run_env_command()
                    .' '.escapeshellarg($castorBin).' dead-code',
                150,
            ),
        ],
        'cs-check' => [
            'cmd' => timeout_check_command(
                qa_check_run_env_command().' '.$phpBin.' vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.dist.php --dry-run --no-ansi'
                    .' --format=json --show-progress=none',
                30,
            ),
        ],
        'docs:validate' => [
            'cmd' => timeout_check_command(
                qa_check_run_env_command().' '.escapeshellarg($castorBin).' docs:validate',
                30,
            ),
        ],
        'catalog:version-check' => [
            'cmd' => timeout_check_command(
                qa_check_run_env_command().' '.escapeshellarg($castorBin).' catalog:version-check',
                15,
            ),
        ],
    ];

    // DB schema must be ready before the test / controller-replay / TUI
    // lanes start. Prewarm the fixture kernel and replay children’s debug container.
    // Migrate once (idempotent). Bound by remaining wall
    // so an unbounded migrate cannot outlive the absolute 210s budget.
    castor_check_fail_if_wall_exceeded($checkWallDeadline, 'before test database migration');
    $migrateTimeout = min(30, castor_check_remaining_wall_seconds($checkWallDeadline));
    $migrate = run_quiet_command(timeout_check_command(
        qa_check_run_env_command().' APP_ENV=test APP_DEBUG=0 '.\PHP_BINARY.' bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration'
        .' && '.qa_check_run_env_command().' APP_ENV=test APP_DEBUG=1 '.\PHP_BINARY.' bin/console cache:warmup --no-interaction',
        $migrateTimeout,
    ));
    if (0 !== $migrate->getExitCode()) {
        fail_quality('test database migration failed: '.$migrate->getErrorOutput());
    }

    // Tmux is required for the deterministic TUI E2E lane.
    // Fail early with a clear diagnostic instead of letting the
    // TUI lane time out or skip silently.
    $which = trim(shell_exec('which tmux 2>/dev/null') ?? '');
    if ('' === $which) {
        fail_quality('tmux is not installed. The QA gate requires tmux for the TUI E2E lane. Install it with your package manager.');
    }

    $failures = [];
    $timings = [];

    $GLOBALS['CASTOR_CHECK_AGGREGATING'] = true;
    try {
        castor_check_fail_if_wall_exceeded(
            $checkWallDeadline,
            'before lanes started (preflight/setup overrun)',
        );

        $useParallel = \PHP_SAPI === 'cli' && function_exists('proc_open');
        if ($useParallel) {
            run_check_commands_parallel($allCheckCommands, $failures, $timings, $checkWallDeadline);
        } else {
            run_check_commands_sequential($allCheckCommands, $failures, $timings, $checkWallDeadline);
        }
    } finally {
        unset($GLOBALS['CASTOR_CHECK_AGGREGATING']);
        unset($GLOBALS['CASTOR_PHAR_READY']);
        // Detached tmux panes live outside the lane setsid tree; finalize exact-run
        // sessions here so external lane timeouts still release QA-owned resources
        // before leak assertions can abort the check body.
        finalize_qa_run_tui_tmux_sessions($qaRunId);
    }

    // Check the wall after safe exact-run cache cleanup.
    finalize_castor_check_run(
        $qaRunId,
        $failures,
        $timings,
        array_keys($allCheckCommands),
        $checkWallDeadline,
        $checkStartedAt,
    );
}

/**
 * Post-lane assertions shared by success and failure paths (no auto-kill).
 *
 * Ordering is intentional:
 * 1. lane artifact integrity
 * 2. exact-run process/tmux leak assertion (fail_quality never returns on failure)
 * 3. publish completion and reclaim exact QA scopes (only after leak assertion returns)
 * 4. absolute wall check (post-cleanup)
 * 5. lane-failure quality result or quality ok
 *
 * @param array<string, string>    $failures
 * @param array<string, float|int> $timings
 * @param list<string>             $laneSteps
 * @param float                    $checkWallDeadline absolute hrtime-seconds deadline from check() entry
 */
function finalize_castor_check_run(
    string $qaRunId,
    array $failures,
    array $timings,
    array $laneSteps,
    float $checkWallDeadline,
    float $checkStartedAt,
): void {
    assert_castor_check_lane_artifacts_integrity($laneSteps);
    // Only delete exact-run cache roots after process/tmux leak assertion returns.
    // On leak failure assert_castor_check_run_no_process_leaks exits via fail_quality
    // and never returns, so cleanup below is skipped and caches remain for diagnosis.
    assert_castor_check_run_no_process_leaks($qaRunId);
    \CastorTasks\complete_qa_run($qaRunId, \CastorTasks\project_root_dir());

    // Post-lane quality guards after cleanup: wall overruns must still fail the
    // gate, but must not strand exact-run cache trees when those guards fire.
    castor_check_fail_if_wall_exceeded($checkWallDeadline, 'during post-lane finalizers (after exact-run cache cleanup)');

    if ([] !== $failures) {
        fail_quality('quality failed:'.\PHP_EOL.format_step_failures($failures));
    }

    echo sprintf('

quality: ok (cumulative lanes: %.1fs; elapsed: %.1fs)
', array_sum($timings), (hrtime(true) / 1e9) - $checkStartedAt);
}

// ─── Stale worker cleanup ────────────────────────────────────────

/**
 * Kill stale workers from previous castor check runs in this checkout.
 *
 * Matches leaked PHAR or source `bin/console` messenger:consume /
 * agent --controller children, stale vendor/bin/phpunit processes, and
 * orphaned castor check runs rooted in the current checkout.
 *
 * Safety boundaries (Linux `/proc` fail-safe):
 * - Only PIDs owned by `posix_geteuid()` are considered; root-owned or
 *   other-user workers are never signaled (Castor is expected to run as the
 *   normal non-root developer user, not as root).
 * - Checkout membership uses argv containing `$root` OR `/proc/<pid>/cwd`
 *   under `$root` (readlink may fail for dead/zombie PIDs — then the PID is
 *   skipped rather than killed).
 * - Does not touch sibling worktrees, the llama.cpp server, or any PID on
 *   the current Castor process ancestry (timeout/shell/Symfony Process/Hatfield
 *   launchers included).
 * - Skips messenger:consume / agent --controller PIDs whose /proc environ
 *   contains HATFIELD_SESSION_ID= (live Hatfield session control-plane workers).
 *   Silent when no stale workers exist.
 */
function _stale_check_worker_owned_by_current_user(int $pid): bool
{
    if ($pid <= 1) {
        return false;
    }
    $stat = @stat("/proc/{$pid}");
    if (false === $stat) {
        return false;
    }

    return $stat['uid'] === posix_geteuid();
}

/**
 * True when the process cwd is under $root.  Used when argv does not embed
 * the checkout path (e.g. replay E2E cwd = isolated `var/tmp/test-*`, or
 * relative `vendor/bin/phpunit` / `castor check` launched from a subdir).
 */
function _stale_check_worker_cwd_under_root(int $pid, string $root): bool
{
    $cwdLink = "/proc/{$pid}/cwd";
    $cwd = @readlink($cwdLink);
    if (false === $cwd || '' === $cwd) {
        return false;
    }
    $rootReal = realpath($root);
    $cwdReal = realpath($cwd);
    if (false === $rootReal || false === $cwdReal) {
        return false;
    }
    $prefix = rtrim($rootReal, '/').'/';

    return $cwdReal === $rootReal || str_starts_with($cwdReal, $prefix);
}

/**
 * Parent PID from Linux /proc, or null when unavailable.
 */
function _stale_check_worker_parent_pid(int $pid): ?int
{
    if ($pid <= 1) {
        return null;
    }

    $status = @file_get_contents("/proc/{$pid}/status");
    if (false === $status) {
        return null;
    }

    if (!preg_match('/^PPid:\s+(\d+)/m', $status, $m)) {
        return null;
    }

    $ppid = (int) $m[1];
    if ($ppid <= 0 || $ppid === $pid) {
        return null;
    }

    return $ppid;
}

/**
 * PIDs on the chain from the current Castor PHP process up through parents.
 *
 * Castor is often launched under timeout, a shell, Symfony Process, or Hatfield
 * tool workers. Stale cleanup matches `castor check` by cwd-under-checkout plus
 * cmdline substring; without this guard, an ancestor timeout wrapper can be
 * killed and abort the active gate before lanes run.
 *
 * @return array<int, true> pid => true
 */
function _stale_check_worker_protected_launcher_ancestry(): array
{
    $protected = [];
    $pid = getmypid();
    $seen = [];

    while ($pid > 1) {
        if (isset($seen[$pid])) {
            break;
        }
        $seen[$pid] = true;
        $protected[$pid] = true;

        $ppid = _stale_check_worker_parent_pid($pid);
        if (null === $ppid) {
            break;
        }

        $pid = $ppid;
    }

    return $protected;
}

function _stale_check_worker_belongs_to_checkout(int $pid, string $cmdline, string $root): bool
{
    $rootPat = preg_quote($root, '/');
    if (preg_match("/{$rootPat}/", $cmdline)) {
        return true;
    }

    return _stale_check_worker_cwd_under_root($pid, $root);
}

/**
 * True when the process environment marks an active Hatfield session consumer.
 *
 * HeadlessController passes HATFIELD_SESSION_ID to controller and messenger
 * children; stale cleanup must not kill those siblings when castor check runs
 * from inside the same checkout/session (see issue #208).
 */
function _stale_check_worker_has_hatfield_session_env(int $pid): bool
{
    if ($pid <= 1) {
        return false;
    }

    $pidEnv = @file_get_contents("/proc/{$pid}/environ");
    if (false === $pidEnv || '' === $pidEnv) {
        return false;
    }

    return str_contains($pidEnv, 'HATFIELD_SESSION_ID=');
}

/**
 * @return list<array{pid:int, cmdline:string, reason:string}>
 */
function collect_stale_check_worker_candidates(string $root): array
{
    $output = [];
    @exec('ps -eo pid=,args= 2>/dev/null', $output);
    if ([] === $output) {
        return [];
    }

    $protectedLauncherPids = _stale_check_worker_protected_launcher_ancestry();
    $pharGlob = $root.'/var/tmp/phar/hatfield.phar';
    $pharPat = preg_quote($pharGlob, '/');
    $consolePat = preg_quote($root.'/bin/console', '/');

    $candidates = [];
    foreach ($output as $raw) {
        $line = trim($raw);
        if ('' === $line) {
            continue;
        }
        if (!preg_match('/^\s*(\d+)\s+(.+)$/s', $line, $m)) {
            continue;
        }
        $pid = (int) $m[1];
        if ($pid <= 1 || isset($protectedLauncherPids[$pid])) {
            continue;
        }
        if (!_stale_check_worker_owned_by_current_user($pid)) {
            continue;
        }
        $cmdline = $m[2];

        if (!_stale_check_worker_belongs_to_checkout($pid, $cmdline, $root)) {
            continue;
        }

        if (preg_match("/{$pharPat}/", $cmdline)
            && (str_contains($cmdline, 'messenger:consume')
                || str_contains($cmdline, 'agent --controller'))) {
            if (_stale_check_worker_has_hatfield_session_env($pid)) {
                continue;
            }
            $candidates[] = ['pid' => $pid, 'cmdline' => $cmdline, 'reason' => 'leaked phar messenger/controller'];
            continue;
        }

        if (preg_match("/{$consolePat}/", $cmdline)
            && (str_contains($cmdline, 'messenger:consume')
                || str_contains($cmdline, 'agent --controller'))) {
            if (_stale_check_worker_has_hatfield_session_env($pid)) {
                continue;
            }
            $candidates[] = ['pid' => $pid, 'cmdline' => $cmdline, 'reason' => 'leaked source messenger/controller'];
            continue;
        }

        if (str_contains($cmdline, 'vendor/bin/phpunit')) {
            $candidates[] = ['pid' => $pid, 'cmdline' => $cmdline, 'reason' => 'stale phpunit'];
            continue;
        }

        if (str_contains($cmdline, 'castor check')) {
            $candidates[] = ['pid' => $pid, 'cmdline' => $cmdline, 'reason' => 'stale castor check'];
        }
    }

    return $candidates;
}

/**
 * Last-resort debug cleanup for leaked QA workers in this checkout.
 *
 * Not invoked by `castor check`. Prefer fixing lifecycle leaks at the source.
 */
function cleanup_stale_check_workers(string $root): void
{
    $candidates = collect_stale_check_worker_candidates($root);
    if ([] === $candidates) {
        return;
    }

    $pidsToKill = array_map(static fn (array $row): int => $row['pid'], $candidates);
    $pidList = implode(' ', $pidsToKill);
    echo "Killing stale check worker PIDs: {$pidList}\n";

    foreach ($pidsToKill as $pid) {
        @posix_kill($pid, \SIGTERM);
    }
    usleep(1_000_000);
    foreach ($pidsToKill as $pid) {
        if (@posix_kill($pid, 0)) {
            @posix_kill($pid, \SIGKILL);
        }
    }
}

#[AsTask(name: 'cleanup:workers:list', namespace: 'clean', description: 'List stale QA worker candidates in this checkout (dry-run)')]
function cleanup_workers_list(): void
{
    $root = (false !== ($_rp = realpath(__DIR__.'/..')) ? $_rp : __DIR__.'/..');
    $candidates = collect_stale_check_worker_candidates($root);
    if ([] === $candidates) {
        echo "No stale QA worker candidates in {$root}\n";
        exit(0);
    }

    echo "Stale QA worker candidates in {$root}:\n";
    foreach ($candidates as $row) {
        echo sprintf("  pid=%d reason=%s\n    %s\n", $row['pid'], $row['reason'], $row['cmdline']);
    }
    echo "\nUse castor clean:cleanup:workers only as explicit last resort after investigating leaks.\n";
    exit(0);
}

#[AsTask(name: 'cleanup:workers', namespace: 'clean', description: 'Kill stale QA workers in this checkout (last-resort debug only)')]
function cleanup_workers(): void
{
    $root = (false !== ($_rp = realpath(__DIR__.'/..')) ? $_rp : __DIR__.'/..');
    $before = collect_stale_check_worker_candidates($root);
    if ([] === $before) {
        echo "No stale QA worker candidates in {$root}\n";
        exit(0);
    }

    echo "Last-resort cleanup — investigate lifecycle leaks instead of relying on this.\n";
    cleanup_stale_check_workers($root);
    $after = collect_stale_check_worker_candidates($root);
    if ([] === $after) {
        echo "Cleanup complete.\n";
        exit(0);
    }

    echo "Some candidates may still be alive (zombies or respawned). Re-run castor clean:cleanup:workers:list.\n";
    exit(1);
}

// ─── Check command runners ───────────────────────────────────────

/**
 * Run check steps in parallel via proc_open subprocesses.
 *
 * Each step's stdout+stderr is captured to
 * var/reports/check-<step>.log.  The parent waits for all
 * processes, then prints a combined timing summary.
 *
 * @param array<string,array{cmd:string}> $steps
 * @param array<string,string>            $failures out
 * @param array<string,float|int>         $timings  out
 *
 * @param-out array<string,string>        $failures
 * @param-out array<string,float|int>     $timings
 */
function run_check_commands_parallel(array $steps, array &$failures, array &$timings, ?float $checkWallDeadline = null): void
{
    $logFiles = [];
    $commands = [];
    $timeouts = [];
    if (null === $checkWallDeadline) {
        $remainingWall = castor_test_runner_max_seconds();
    } else {
        castor_check_fail_if_wall_exceeded($checkWallDeadline, 'before parallel lanes');
        $remainingWall = castor_check_remaining_wall_seconds($checkWallDeadline);
    }

    foreach ($steps as $step => $info) {
        $logFiles[$step] = report_path("check-{$step}.log");
        $commands[$step] = [
            'cmd' => $info['cmd'],
            'log' => $logFiles[$step],
        ];
        // Extract the shell-timeout seconds from the step command so
        // Castor can enforce a belt-and-suspenders hard timeout in the
        // poll loop.  Shell timeouts may not kill the full descendant
        // tree; the Castor-level timeout guarantees we never hang on a
        // blocked pipe.
        $laneTimeout = castor_test_runner_max_seconds();
        if (preg_match('/^timeout\s+.*?\s+(\d+)s\s/', $info['cmd'], $m)) {
            // Prefer the shell budget itself (already the intended kill time).
            // Do not pad past the absolute 210s wall / remaining gate budget.
            $laneTimeout = (int) $m[1];
        }
        $timeouts[$step] = max(1, min($laneTimeout, $remainingWall, castor_test_runner_max_seconds()));
    }
    @mkdir(\CastorTasks\reports_dir(), 0755, true);

    echo 'Running steps in parallel (proc_open):
';
    foreach (array_keys($steps) as $step) {
        $to = $timeouts[$step] ?? castor_test_runner_max_seconds();
        echo "  - {$step} (hard timeout {$to}s)\n";
    }
    echo "  wall remaining: {$remainingWall}s / max ".castor_test_runner_max_seconds()."s\n";
    echo '
';

    $results = run_commands_parallel($commands, $timeouts, castor_check_lock_handle(project_root_dir()));

    foreach ($steps as $step => $_) {
        $result = $results[$step] ?? ['exitCode' => -1, 'output' => 'proc_open failed', 'duration' => 0];
        $timings[$step] = $result['duration'];
        if (0 !== $result['exitCode']) {
            if (124 === $result['exitCode']) {
                $failures[$step] = 'timed out after '.($timeouts[$step] ?? '?').'s (castor check wall/lane hard stop)';
            } else {
                $failures[$step] = $result['exitCode'] < 0
                    ? $result['output']
                    : 'exit code '.$result['exitCode'];
            }
        }
    }

    echo 'Summary:
';
    foreach ($steps as $step => $_) {
        $status = isset($failures[$step]) ? 'FAIL' : 'OK';
        $duration = $timings[$step] ?? 0;
        echo sprintf('  %-20s %s  (%.1fs)', $step, $status, $duration);
        if (isset($failures[$step])) {
            echo "  — {$failures[$step]}";
        } elseif (is_file($logFiles[$step])) {
            $logContent = file_get_contents($logFiles[$step]);
            if (false !== $logContent) {
                $lines = explode("\n", trim($logContent));
                $lastLine = end($lines);
                if ('' !== $lastLine) {
                    echo "  — {$lastLine}";
                }
            }
        }
        echo '
';
    }
}

/**
 * Fallback sequential runner (proc_open not available).
 *
 * Runs every step in order with per-step timing.
 *
 * @param array<string,array{cmd:string}> $steps
 * @param array<string,string>            $failures out
 * @param array<string,float>             $timings  out
 */
function run_check_commands_sequential(array $steps, array &$failures, array &$timings, ?float $checkWallDeadline = null): void
{
    echo 'Running steps sequentially (proc_open not available):

';

    $overallStart = hrtime(true);
    $wallDeadline = $checkWallDeadline ?? ((hrtime(true) / 1e9) + castor_test_runner_max_seconds());

    foreach ($steps as $step => $info) {
        $remaining = $wallDeadline - (hrtime(true) / 1e9);
        if ($remaining <= 0) {
            $failures[$step] = 'castor check wall exceeded before lane started';
            $timings[$step] = 0.0;
            echo sprintf('  %-20s FAIL (wall exceeded)\n', $step);
            continue;
        }

        $laneTimeout = castor_test_runner_max_seconds();
        if (preg_match('/^timeout\s+.*?\s+(\d+)s\s/', $info['cmd'], $m)) {
            $laneTimeout = (int) $m[1];
        }
        $laneTimeout = max(1, min($laneTimeout, (int) floor($remaining), castor_test_runner_max_seconds()));

        echo sprintf('  %-20s ... ', $step);
        $start = hrtime(true);

        [$argv, $descriptors] = castor_check_lane_spawn($info['cmd'], castor_check_lock_handle(project_root_dir()));
        $process = @proc_open(
            $argv,
            $descriptors,
            $pipes,
        );

        if (!is_resource($process)) {
            $duration = (hrtime(true) - $start) / 1e9;
            $timings[$step] = $duration;
            $failures[$step] = 'proc_open failed';
            echo sprintf('FAIL (%.1fs): proc_open failed
', $duration);
            continue;
        }

        $sid = proc_get_status($process)['pid'];

        // Non-blocking incremental read to prevent hanging when
        // grandchildren survive and hold pipe write ends open.
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $outBuf = '';
        $errBuf = '';
        $deadline = (hrtime(true) / 1e9) + $laneTimeout;
        $timedOut = false;

        while (true) {
            $status = proc_get_status($process);
            $chunk = @fread($pipes[1], 65536);
            if (false !== $chunk && '' !== $chunk) {
                $outBuf .= $chunk;
            }
            $chunk = @fread($pipes[2], 65536);
            if (false !== $chunk && '' !== $chunk) {
                $errBuf .= $chunk;
            }
            if (!$status['running']) {
                break;
            }
            if ((hrtime(true) / 1e9) >= $deadline) {
                $timedOut = true;
                _reap_session($sid > 0 ? $sid : null);
                _reap_process_group($sid > 0 ? $sid : null);
                $outBuf .= "\n[Castor sequential hard timeout after {$laneTimeout}s]";
                break;
            }
            usleep(50000);
        }

        @fclose($pipes[1]);
        @fclose($pipes[2]);
        $exitCode = $timedOut ? 124 : proc_close($process);

        // Reap entire session (primary) + process group (belt-and-suspenders).
        _reap_session($sid > 0 ? $sid : null);
        _reap_process_group($sid > 0 ? $sid : null);

        $duration = (hrtime(true) - $start) / 1e9;
        $timings[$step] = $duration;

        if (0 !== $exitCode) {
            $failures[$step] = 124 === $exitCode
                ? "timed out after {$laneTimeout}s (castor check wall/lane hard stop)"
                : 'exit code '.$exitCode;
            echo sprintf('FAIL (%.1fs): %s
', $duration, $failures[$step]);
        } else {
            echo sprintf('ok (%.1fs)
', $duration);
        }
    }

    echo sprintf('
Total: %.1fs
', (hrtime(true) - $overallStart) / 1e9);
}
