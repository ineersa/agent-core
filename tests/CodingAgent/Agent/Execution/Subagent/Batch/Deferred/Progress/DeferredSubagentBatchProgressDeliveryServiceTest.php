<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\Batch\Deferred\Progress;

use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressDeliveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressSnapshotFactory;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Tests\Support\RecordingRuntimeEventSink;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class DeferredSubagentBatchProgressDeliveryServiceTest extends IsolatedKernelTestCase
{
    /** Only a consumer writes events to its stdout; elsewhere that is the front-end's own channel. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testSnapshotIsReturnedAndShownOnlyByAConsumer(bool $consumer): void
    {
        $c = self::getContainer();
        $repo = $c->get(DeferredSubagentBatchRepository::class);
        $repo->reserveBatch('lifecycle', 'parent', 1, 'call', 3, new \DateTimeImmutable('+1 hour'), new DeferredSubagentBatchChildIntentDTO('child', 'artifact', 'worker', 'task', 'model', 'medium'));
        $sink = new RecordingRuntimeEventSink();

        $progress = (new DeferredSubagentBatchProgressDeliveryService($c->get(DeferredSubagentBatchProgressSnapshotFactory::class), $c->get(NormalizerInterface::class), $sink, $consumer, $repo))
            ->deliver($repo->findByLifecycleId('lifecycle'));

        $this->assertSame(['running', 'child'], [$progress['status'], $progress['agent_run_id']]);
        $this->assertArrayNotHasKey('active_tool', $progress);
        $this->assertEquals($consumer ? [new RuntimeEvent('tool_execution.output_delta', 'parent', 0, [
            'tool_call_id' => 'call', 'delta' => '', 'order_index' => 3, 'subagent_progress' => $progress,
        ])] : [], $sink->drain(''));
    }
}
