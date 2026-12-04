<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller\E2E;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Config\ConfigCache;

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
        $cacheRoot = $this->controllerSubprocessEnv()['HATFIELD_CACHE_DIR'];
        $containers = glob($cacheRoot.'/test/*KernelTestDebugContainer_*.php.meta') ?: [];
        $this->assertCount(1, $containers, 'Castor setup must prewarm the replay debug container before controller startup');
        $metadata = $containers[0];
        $this->assertTrue((new ConfigCache(substr($metadata, 0, -5), true))->isFresh(), 'Replay must start with a fresh debug container');
        $metadataInode = fileinode($metadata);
        $this->spawnController();
        $this->waitForEvent('runtime.ready', $this->controllerReadyTimeout());
        clearstatcache(true, $metadata);
        $this->assertSame($metadataInode, fileinode($metadata), 'Controller and broker must reuse the prewarmed container, not republish its metadata');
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
