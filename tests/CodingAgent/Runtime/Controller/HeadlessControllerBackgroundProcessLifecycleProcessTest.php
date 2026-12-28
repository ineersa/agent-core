<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller;

use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\ControllerReplayE2eTestCase;
use Ineersa\CodingAgent\Tests\Runtime\Controller\E2E\Support\ControllerReplayBackgroundProcessSeeder;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Thesis: ordinary controller startup and shutdown retain completed native
 * execution evidence needed for same-intent replay.
 *
 * This is intentionally a controller-process proof rather than listener-only
 * dispatch: each seed uses the same isolated app SQLite database and
 * .hatfield tree as the source controller subprocess.
 *
 * @group controller-replay
 */
#[Group('controller-replay')]
final class HeadlessControllerBackgroundProcessLifecycleProcessTest extends ControllerReplayE2eTestCase
{
    protected function tearDown(): void
    {
        $this->stopProcess();
        if (isset($this->tempDir) && '' !== $this->tempDir) {
            TestDirectoryIsolation::removeDirectory($this->tempDir);
        }
        $this->tempDir = '';
        TestCase::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function shutdownSignals(): iterable
    {
        yield 'SIGTERM' => ['SIGTERM'];
        yield 'SIGINT' => ['SIGINT'];
        yield 'SIGHUP' => ['SIGHUP'];
    }

    #[DataProvider('shutdownSignals')]
    public function testControllerRetainsAcceptedEvidenceAtStartupAndShutdown(string $signalName): void
    {
        $startup = $this->seedAcceptedFinished('startup');

        $this->spawnController();
        $this->waitForEvent('runtime.ready', $this->controllerReadyTimeout());
        $this->assertSeedRetained($startup);

        // The event loop owns the controller signals once it handles a command.
        $this->writeCommand(['v' => 1, 'id' => 'event-loop-probe', 'type' => 'unsupported_probe', 'runId' => 'probe']);
        $probe = $this->collectEventsUntil(null, 5.0, static fn (array $event): bool => 'command.rejected' === ($event['type'] ?? '')
            && 'event-loop-probe' === ($event['payload']['commandId'] ?? null));
        $this->assertContains('command.rejected', array_column($probe, 'type'), $this->collectDiagnostics($probe));

        $shutdown = $this->seedAcceptedFinished('shutdown');
        $this->signalOwnedControllerAndWaitForExit($signalName);
        $this->assertSeedRetained($shutdown);
    }

    protected function tempDirPrefix(): string
    {
        return 'controller-background-process-lifecycle';
    }

    /**
     * @return array{id: int, log: string, status: string, pid: string}
     */
    private function seedAcceptedFinished(string $prefix): array
    {
        return ControllerReplayBackgroundProcessSeeder::seedAcceptedFinished(
            $this->tempDir,
            $this->appDatabaseFilename(),
            $this->sessionId,
            $prefix,
        );
    }

    /**
     * @param array{id: int, log: string, status: string, pid: string} $seed
     */
    private function assertSeedRetained(array $seed): void
    {
        $this->assertTrue(
            ControllerReplayBackgroundProcessSeeder::recordExists(
                $this->tempDir,
                $this->appDatabaseFilename(),
                $seed['id'],
            ),
        );
        $this->assertFileExists($seed['log']);
        $this->assertFileExists($seed['status']);
        $this->assertFileExists($seed['pid']);
    }

    private function signalOwnedControllerAndWaitForExit(string $signalName): void
    {
        $signal = match ($signalName) {
            'SIGTERM' => \SIGTERM,
            'SIGINT' => \SIGINT,
            'SIGHUP' => \SIGHUP,
            default => throw new \InvalidArgumentException('Unsupported shutdown signal '.$signalName),
        };
        $rootPid = $this->controllerRootPid();
        $this->assertGreaterThan(1, $rootPid, 'Owned controller PID is unavailable.');
        $this->assertTrue(posix_kill($rootPid, $signal), 'Unable to signal the owned controller root.');

        // Reading is part of waiting. The controller can still write while shutting down
        // (PHP flushes its output buffers then), and a write left unread blocks once the
        // pipe is full, and with it the exit. collectEventsUntil() reads both output pipes
        // on every pass while it waits for the controller to exit; the cap only bounds a
        // controller that has not exited by then.
        $events = $this->collectEventsUntil(null, 5.0);

        $this->assertFalse(
            $this->isRunning(),
            'Controller did not exit after '.$signalName.'. '.$this->collectDiagnostics($events),
        );
        $status = proc_get_status($this->process);
        $this->assertFalse(
            $status['signaled'],
            'Controller must run its shutdown handler for '.$signalName.', not die by signal.',
        );
        $this->assertSame(
            0,
            $status['exitcode'],
            'Controller must exit normally through PHP shutdown after '.$signalName.'.',
        );
    }

    private function appDatabaseFilename(): string
    {
        return 'app_test-replay-'.$this->sessionId.'.sqlite';
    }
}
