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
 * dies, and the test waits for that with a blocking flock: no poll and no settle time.
 *
 * A hang is the failure mode. If the runner leaves the `sleep` alive, the blocking flock waits until the test lane's own hard
 * timeout (210 s for `castor test`, 120 s in `castor check`) kills the run. The `sleep` outlives both caps, so the wait can never
 * end because it finished on its own and let a broken runner pass.
 */
final class ProcessRunnerCleanupTest extends TestCase
{
    /** Longer than every test lane's hard timeout; see the class docblock. */
    private const int LEAK_SECONDS = 300;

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
            'exec 9>>"$CASTOR_LEAK_LOCK"; flock -x 9; sleep '.self::LEAK_SECONDS.' & exec 9>&-; '.self::reportHeld(),
            null,
            0,
            ['held'],
        ];

        // Job control gives the leaked process its own process group in the lane's session.
        yield 'normal exit, separate process group' => [
            'bash -c '.escapeshellarg(
                'set -m; exec 9>>"$CASTOR_LEAK_LOCK"; flock -x 9; sleep '.self::LEAK_SECONDS.' & exec 9>&-; '
                .'[ "$(ps -o pgid= -p $!)" != "$(ps -o pgid= -p $$)" ] && echo separate-pgid; '
                .self::reportHeld(),
            ),
            null,
            0,
            ['held', 'separate-pgid'],
        ];

        // The lane outlives its step timeout while the leaked process holds the lock.
        yield 'hard timeout' => [
            'exec 9>>"$CASTOR_LEAK_LOCK"; flock -x 9; sleep '.self::LEAK_SECONDS.' & exec 9>&-; '.self::reportHeld().' wait',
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
        // Hangs, instead of failing, if a process the lane started survived the runner.
        $this->waitForLockRelease($lockFile);
    }

    /** Shell snippet that prints `held` while another process holds the lock. */
    private static function reportHeld(): string
    {
        return 'if flock -n "$CASTOR_LEAK_LOCK" true; then echo free; else echo held; fi;';
    }

    /** Block until no process holds the lock; returns only when the last holder has died. */
    private function waitForLockRelease(string $lockFile): void
    {
        $handle = fopen($lockFile, 'cb');
        $this->assertIsResource($handle);

        try {
            $this->assertTrue(flock($handle, \LOCK_EX));
            flock($handle, \LOCK_UN);
        } finally {
            fclose($handle);
        }
    }
}
