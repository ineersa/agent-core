<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\Batch\Deferred\Projection;

use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildProjectionDTO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DeferredSubagentBatchProjectionDTOTest extends TestCase
{
    public function testChildIsTheOneReservedChild(): void
    {
        $batch = $this->batch(1);

        $this->assertSame($batch->children[0], $batch->child());
    }

    /** Stored batches with no child or several still load; only using them as one invocation fails. */
    #[TestWith([0])]
    #[TestWith([2])]
    public function testChildRefusesABatchThatIsNotOneInvocation(int $children): void
    {
        $batch = $this->batch($children);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Deferred invocation requires exactly one reserved child.');

        $batch->child();
    }

    private function batch(int $children): DeferredSubagentBatchProjectionDTO
    {
        $rows = [];
        for ($index = 1; $index <= $children; ++$index) {
            $rows[] = new DeferredSubagentChildProjectionDTO(
                batchLifecycleId: 'batch',
                batchIndex: $index,
                childRunId: 'child-'.$index,
                artifactId: 'agent_'.$index,
                agentName: 'scout',
                task: 'task',
                launchModel: 'test/model',
                launchReasoning: 'medium',
                launchStatus: DeferredSubagentChildLaunchStatusEnum::Launched,
                childEventCursor: 1,
                childLifecycleProjection: null,
                startedAt: null,
                terminalCompletedAt: null,
                terminalStatus: null,
                projectionVersion: 1,
            );
        }

        return new DeferredSubagentBatchProjectionDTO(
            lifecycleId: 'batch',
            parentRunId: 'parent',
            parentTurnNo: 1,
            parentToolCallId: 'call',
            parentOrderIndex: 0,
            launchStatus: DeferredSubagentBatchLaunchStatusEnum::Launched,
            aggregateProgressRevision: 1,
            deliveredProgressRevision: 0,
            terminalCompletionEnqueuedAt: null,
            startedAt: null,
            deadlineAt: null,
            createdAt: new \DateTimeImmutable('2026-01-01T00:00:00Z'),
            projectionVersion: 1,
            children: $rows,
        );
    }
}
