<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Castor;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Proves that `run_commands_parallel()` kills what a lane leaves behind.
 *
 * Each lane takes an flock on the file named by `CASTOR_LEAK_LOCK`, starts a
 * `sleep` that inherits the locked descriptor, drops its own descriptor and
 * confirms the lock is still held: from then on only the leaked `sleep` keeps it. The lock becomes free exactly when that process
 * dies, so the test observes the cleanup instead of guessing a settle time.
 */
final class ProcessRunnerCleanupTest extends TestCase
{
    /** Safety cap for the kernel to release the lock after the runner's SIGKILL. */
    private const float LOCK_RELEASE_CAP_SECONDS = 5.0;

    private string $work;

    protected function setUp(): void
    {
        require_once ProjectDir::get().'/.castor/process.php';
        $this->work = TestDirectoryIsolation::createProjectTempDir('castor-process-cleanup');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->work);
    }

    /**
     * @return iterable<string, array{0: string, 1: ?int, 2: int, 3: list<string>}>
     */
    public static function leakingLanes(): iterable
    {
        // The leaked process shares the lane's process group.
        yield 'normal exit' => [
            'exec 9>>"$CASTOR_LEAK_LOCK"; flock -x 9; sleep 120 & exec 9>&-; '.self::reportHeld(),
            null,
            0,
            ['held'],
        ];

        // Job control gives the leaked process its own process group in the lane's session.
        yield 'normal exit, separate process group' => [
            'bash -c '.escapeshellarg(
                'set -m; exec 9>>"$CASTOR_LEAK_LOCK"; flock -x 9; sleep 120 & exec 9>&-; '
                .'[ "$(ps -o pgid= -p $!)" != "$(ps -o pgid= -p $$)" ] && echo separate-pgid; '
                .self::reportHeld(),
            ),
            null,
            0,
            ['held', 'separate-pgid'],
        ];

        // The lane outlives its step timeout while the leaked process holds the lock.
        yield 'hard timeout' => [
            'exec 9>>"$CASTOR_LEAK_LOCK"; flock -x 9; sleep 120 & exec 9>&-; '.self::reportHeld().' wait',
            1,
            124,
            ['held', '[Castor hard timeout after 1s]'],
        ];
    }

    /**
     * @param list<string> $expectedOutput
     */
    #[DataProvider('leakingLanes')]
    public function testRunnerKillsProcessesTheLaneLeaves(string $lane, ?int $timeout, int $expectedExitCode, array $expectedOutput): void
    {
        $lockFile = $this->work.'/leak.lock';
        putenv('CASTOR_LEAK_LOCK='.$lockFile);
        try {
            $result = run_commands_parallel(['leak' => ['cmd' => $lane]], null === $timeout ? [] : ['leak' => $timeout])['leak'];
        } finally {
            putenv('CASTOR_LEAK_LOCK');
        }

        $this->assertSame($expectedExitCode, $result['exitCode'], $result['output']);
        foreach ($expectedOutput as $expected) {
            $this->assertStringContainsString($expected, $result['output']);
        }
        $this->assertTrue($this->lockBecomesFree($lockFile), 'A process the lane started still holds its lock after the runner returned.');
    }

    /** Shell snippet that prints `held` while another process holds the lock. */
    private static function reportHeld(): string
    {
        return 'if flock -n "$CASTOR_LEAK_LOCK" true; then echo free; else echo held; fi;';
    }

    private function lockBecomesFree(string $lockFile): bool
    {
        $handle = fopen($lockFile, 'cb');
        $this->assertIsResource($handle);

        try {
            $deadline = hrtime(true) / 1e9 + self::LOCK_RELEASE_CAP_SECONDS;
            do {
                if (flock($handle, \LOCK_EX | \LOCK_NB)) {
                    flock($handle, \LOCK_UN);

                    return true;
                }
                usleep(10_000);
            } while (hrtime(true) / 1e9 < $deadline);

            return false;
        } finally {
            fclose($handle);
        }
    }
}
