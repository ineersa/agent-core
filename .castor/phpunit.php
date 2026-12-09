<?php

declare(strict_types=1);

/**
 * PHPUnit / unit-test task definitions, configuration, and workers.
 *
 * Contains the `test` command (ParaTest-powered parallel by default,
 * sequential fallback for --filter and when ParaTest is unavailable.
 *
 * =========================================================================
 * MAINT-05B: Replaced custom file-shard fan-out with ParaTest as the
 * default `castor test` path.  The old `coding_agent_shard_groups`,
 * `build_test_worker_command`, and `build_test_variants_commands`
 * helpers have been removed.  Sequential PHPUnit is kept as an
 * internal fallback for --filter and when ParaTest is unavailable.
 * =========================================================================
 * MAINT-05E: Removed old live-LLM TUI E2E shard builders; the TUI
 * E2E suite is now a single deterministic replay-backed journey.
 * =========================================================================
 */

use Castor\Attribute\AsOption;
use Castor\Attribute\AsTask;
use ParaTest\ParaTestCommand;

use function CastorTasks\check_lane_paratest_processes;
use function CastorTasks\phar_ensure;
use function CastorTasks\report_path;

require_once __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/shared.php';
require_once __DIR__.'/env.php';

// ─── Sequential baseline (deterministic, default) ────────────────

/**
 * Build the sequential PHPUnit command for the unit/integration
 * test suite (all suites, excluding E2E and real-LLM groups).
 *
 * This is used by both `castor test` (deterministic baseline) and
 * the unit/integration lane inside `castor check`.
 */
function build_sequential_phpunit_command(string $pharEnv): string
{
    $phpBin = \PHP_BINARY;
    $strictFlags = phpunit_strict_issue_flags();
    $llmFlags = ' --colors=never --no-progress';
    $junitFlag = ' --log-junit='.report_path('phpunit-sequential.junit.xml');

    // Exclude phar/native-artifact groups from the default suite: they require
    // packaged artifacts and use real PHPUnit skips when inputs are absent,
    // which would fail under --fail-on-all-issues. Run them via filters with
    // HATFIELD_BINARY_PATH / HATFIELD_NATIVE_BINARY_PATH or distribution:verify.
    // acp-live needs a live model: `castor test:acp-live` is its only entry.
    return qa_observability_env_command().' APP_ENV=test '.$pharEnv.$phpBin.' vendor/bin/phpunit'
        .' --bootstrap='.escapeshellarg(paratest_bootstrap_path())
        .' --exclude-group tui-e2e-replay --exclude-group controller-replay --exclude-group acp-live --exclude-group phar --exclude-group native-artifact'
        .' '.$strictFlags.$llmFlags.$junitFlag;
}

// ─── Full test suite task (ParaTest parallel by default) ─────────

/**
 * Run the full unit/integration test suite — ParaTest PARALLEL by default.
 *
 * Defaults to ParaTest for fast multi-core execution (excludes TUI E2E,
 * live LLM, and controller/messenger E2E groups).  Falls back to
 * deterministic sequential PHPUnit when ParaTest is unavailable or when
 * --filter is used (ParaTest --filter can be unreliable with path/namespace
 * overlap).
 *
 * Each ParaTest worker gets its own SQLite files and compiled Symfony
 * cache directory (via TEST_TOKEN + optional HATFIELD_QA_LANE in
 * tests/paratest-bootstrap.php). DAMA still wraps each method in a
 * transaction.
 *
 * MAINT-05B: ParaTest is now the default.  Sequential PHPUnit is an
 * internal fallback only.
 *
 * MAINT-05F: Added --suite option to target specific test suites.
 */
#[AsTask(name: 'test', description: 'Run unit/integration tests (ParaTest parallel by default)')]
function test(
    ?string $filter = null,
    ?string $suite = null,
    #[AsOption(description: 'Generate HTML, Clover XML and text coverage reports (requires Xdebug; sequential)')]
    bool $coverage = false,
    #[AsOption(description: 'Include branch/path coverage; implies --coverage (slower)')]
    bool $coveragePaths = false,
): void {
    $coverage = $coverage || $coveragePaths;
    if ($coverage && !extension_loaded('xdebug')) {
        fail_quality('Coverage requires Xdebug in the PHP CLI used by Castor.');
    }
    \CastorTasks\initialize_standalone_qa_run();
    // Test DB schema readiness (bounded setup; session-reaped on hang).
    @mkdir('var/test', 0755, true);
    $migrate = run_test_db_migrate_bounded(
        qa_observability_env_command().' APP_ENV=test '.\PHP_BINARY.' bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration'
    );
    if (0 !== $migrate['exitCode']) {
        $detail = '' !== trim($migrate['output']) ? $migrate['output'] : 'exit '.$migrate['exitCode'];
        fail_quality('test database migration failed: '.$detail);
    }

    $pharPath = '';
    try {
        $pharPath = phar_ensure();
    } catch (Throwable $e) {
        echo "PHAR ensure skipped: {$e->getMessage()}\n";
    }
    $pharEnv = '' !== $pharPath ? 'HATFIELD_BINARY_PATH='.escapeshellarg($pharPath).' ' : '';

    $start = hrtime(true);

    // Build suite flag for either PHPUnit or ParaTest.
    $suiteFlag = '';
    if (null !== $suite) {
        $suiteFlag = ' --testsuite='.escapeshellarg($suite);
    }

    if (null !== $filter || $coverage) {
        // Filtered and coverage runs use single PHPUnit (ParaTest --filter can be unreliable).
        // Reuse the isolated, bounded runner rather than introducing a second harness.
        // Exclude groups that require live LLM or tmux. Keep phar/native-artifact
        // available so --filter=PharSmokeTest / NativeProcessTopologyTest can run
        // when the caller supplies the packaged artifact env vars.
        // Process-isolated tests also need their own DB/cache, as in ParaTest.
        $coverageFlags = '';
        if ($coverage) {
            $coverageFlags = ' --coverage-html='.escapeshellarg(report_path('coverage-html'))
                .' --coverage-clover='.escapeshellarg(report_path('coverage-clover.xml'))
                .' --coverage-text='.escapeshellarg(report_path('coverage.txt'))
                .($coveragePaths ? ' --path-coverage' : '');
            echo 'Coverage reports: '.report_path('coverage-html/index.html')."\n";
        }
        $phpunitCmd = qa_observability_env_command().($coverage ? ' XDEBUG_MODE=coverage' : '')
            .' APP_ENV=test '.$pharEnv.\PHP_BINARY.' vendor/bin/phpunit'
            .' --bootstrap='.escapeshellarg(paratest_bootstrap_path())
            .$suiteFlag
            .(null === $filter ? ' --exclude-group=phar --exclude-group=native-artifact' : ' --filter='.escapeshellarg($filter))
            .' --exclude-group=tui-e2e-replay --exclude-group=controller-replay --exclude-group=acp-live'
            .$coverageFlags
            .($coverage ? ' --fail-on-empty-test-suite' : '')
            .' '.phpunit_strict_issue_flags()
            .' --colors=never --no-progress --log-junit='.report_path('phpunit-filter.junit.xml');
        $result = run_test_command_bounded('unit-filter', $phpunitCmd, castor_test_runner_max_seconds());
        if ('' !== $result['output']) {
            echo $result['output'];
        }
        $duration = $result['duration'];
        if (124 === $result['exitCode']) {
            echo sprintf("\nTests TIMED OUT after %.1fs (hard cap %ds)\n", $duration, castor_test_runner_max_seconds());
            exit(124);
        }
        if (0 !== $result['exitCode']) {
            echo sprintf("\nTests FAILED (%.1fs)\n", $duration);
            exit($result['exitCode']);
        }
        if ($coverage) {
            foreach (['coverage-html/index.html', 'coverage-clover.xml', 'coverage.txt'] as $report) {
                if (!is_file(report_path($report)) || 0 === filesize(report_path($report))) {
                    fail_quality('Coverage report missing or empty: '.report_path($report));
                }
            }
        }
        echo sprintf("\nTests OK (%.1fs)\n", $duration);
        exit(0);
    }

    // Default: ParaTest parallel acceleration for unit/integration suites.
    // Falls back to sequential PHPUnit when ParaTest is not installed.
    if (!class_exists(ParaTestCommand::class)) {
        echo "ParaTest not installed — falling back to sequential PHPUnit.\n";
        $cmd = build_sequential_phpunit_command($pharEnv);
        $result = run_test_command_bounded('unit-sequential', $cmd, castor_test_runner_max_seconds());
        if ('' !== $result['output']) {
            echo $result['output'];
        }
        $duration = $result['duration'];
        if (124 === $result['exitCode']) {
            echo sprintf("\nTests TIMED OUT after %.1fs (hard cap %ds)\n", $duration, castor_test_runner_max_seconds());
            exit(124);
        }
        if (0 !== $result['exitCode']) {
            echo sprintf("\nTests FAILED (%.1fs)\n", $duration);
            exit($result['exitCode']);
        }
        echo sprintf("\nTests OK (%.1fs)\n", $duration);
        exit(0);
    }

    $bootstrap = paratest_bootstrap_path();
    $strictFlags = phpunit_strict_issue_flags();
    $llmFlags = ' --colors=never --no-progress';
    $junitFlag = ' --log-junit='.report_path('phpunit-parallel.junit.xml');

    $cmd = qa_observability_env_command().' HATFIELD_QA_LANE=unit APP_ENV=test '.$pharEnv.\PHP_BINARY.' vendor/bin/paratest'
        .' --configuration=phpunit.xml.dist'
        .' --bootstrap='.escapeshellarg($bootstrap)
        .$suiteFlag
        .' --exclude-group=tui-e2e-replay --exclude-group=controller-replay --exclude-group=acp-live --exclude-group=phar --exclude-group=native-artifact'
        .' '.$strictFlags.$llmFlags.$junitFlag;

    $result = run_test_command_bounded('unit-paratest', $cmd, castor_test_runner_max_seconds());
    if ('' !== $result['output']) {
        echo $result['output'];
    }
    $duration = $result['duration'];
    if (124 === $result['exitCode']) {
        echo sprintf("\nTests TIMED OUT after %.1fs (hard cap %ds)\n", $duration, castor_test_runner_max_seconds());
        exit(124);
    }
    if (0 !== $result['exitCode']) {
        echo sprintf("\nTests FAILED (%.1fs)\n", $duration);
        exit($result['exitCode']);
    }
    echo sprintf("\nTests OK (%.1fs)\n", $duration);
    exit(0);
}

// ─── Check lane ParaTest command builder ───────────────────────

/**
 * Build the ParaTest command for the unit/integration lane in castor check.
 *
 * This is a standalone command builder — it does NOT call phar_ensure()
 * and does NOT wrap in passthru/exit.  It excludes ALL groups that require
 * live LLM, tmux, or external tooling: tui-e2e-replay,
 * controller-replay, acp-live, and phar.  The gate is fully deterministic.
 */
function build_check_paratest_command(): string
{
    $phpBin = \PHP_BINARY;
    $bootstrap = paratest_bootstrap_path();
    $strictFlags = phpunit_strict_issue_flags();
    $llmFlags = ' --colors=never --no-progress';
    $junitFlag = ' --log-junit='.report_path('phpunit-parallel.junit.xml');

    $processes = check_lane_paratest_processes('unit', 4, 8);

    // Timeout evidence: when this lane is killed at the hard cap, ParaTest's
    // per-worker files under the report directory survive the kill. Each
    // worker's PHPUnit writes its teamcity events (testStarted/testFinished
    // per test) to <tmp-dir>/worker_NN_stdout_*_teamcity while it runs, so
    // the last testStarted without a matching testFinished in a worker file
    // names the test that blocked that worker. --log-teamcity additionally
    // merges the events of every batch that finished before a hang into one
    // report file.
    $paratestTmpDir = report_path('paratest-tmp');
    @mkdir($paratestTmpDir, 0755, true);

    return qa_check_run_env_command().' HATFIELD_QA_LANE=unit APP_ENV=test '.$phpBin.' vendor/bin/paratest'
        .' --processes='.$processes
        .' --configuration=phpunit.xml.dist'
        .' --bootstrap='.escapeshellarg($bootstrap)
        .' --tmp-dir='.escapeshellarg($paratestTmpDir)
        .' --log-teamcity='.escapeshellarg(report_path('paratest-teamcity.log'))
        .' --exclude-group=tui-e2e-replay --exclude-group=controller-replay --exclude-group=acp-live --exclude-group=phar --exclude-group=native-artifact'
        .' '.$strictFlags.$llmFlags.$junitFlag;
}

// ─── ParaTest internal helpers ────────────────────────────────

/**
 * ParaTest per-worker bootstrap path relative to the project root.
 */
function paratest_bootstrap_path(): string
{
    $root = (false !== ($_rp = realpath(__DIR__.'/..')) ? $_rp : __DIR__.'/..');

    return $root.'/tests/paratest-bootstrap.php';
}
