<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\E2E;

use PHPUnit\Framework\Attributes\Group;

/**
 * Cold-controller stop protocol only.
 *
 * Same-process detach/completion/grace journeys were deleted: native ready/PID
 * markers precede async owner registration, so cold foregroundBash queries race
 * the durable row; parent O_RDWR on the release FIFO also competed with the child
 * reader. Retained lower-layer proofs are listed in
 * var/reports/test-cleanup-20261029/background-lifecycle-inventory.md.
 */
#[Group('controller-replay')]
final class ControllerReplayBackgroundBashTest extends ControllerReplayE2eTestCase
{
    public function testStopCommandReturnsCorrelatedUnavailableResultWithoutLaunchingWork(): void
    {
        $this->spawnController();
        $this->waitForEvent('runtime.ready', $this->controllerReadyTimeout());
        $this->writeCommand(['v' => 1, 'id' => 'stop-missing', 'type' => 'stop_bash', 'runId' => $this->sessionId,
            'payload' => ['record_id' => 2147483647]]);
        $events = $this->collectEventsUntil('bg_process.stop.completed', 5);
        $result = $this->indexByType($events)['bg_process.stop.completed'][0] ?? null;
        $this->assertNotNull($result, $this->collectDiagnostics($events));
        $this->assertSame($this->sessionId, $result['runId']);
        $this->assertSame(['commandId' => 'stop-missing', 'available' => false, 'stopped' => false], $result['payload']);
        $this->assertFileDoesNotExist($this->tempDir.'/requests.jsonl');
    }

    protected function tempDirPrefix(): string
    {
        return 'test-controller-background-bash';
    }
}
