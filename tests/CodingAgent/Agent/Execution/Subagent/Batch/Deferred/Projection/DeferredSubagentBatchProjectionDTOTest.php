<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\Batch\Deferred\Projection;

use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildProjectionDTO;
use PHPUnit\Framework\TestCase;

final class DeferredSubagentBatchProjectionDTOTest extends TestCase
{
    public function testChildIsTheReservedChild(): void
    {
        $child = new DeferredSubagentChildProjectionDTO(
            batchLifecycleId: 'batch',
            childRunId: 'child',
            artifactId: 'agent_1',
            agentName: 'scout',
            task: 'task',
            launchModel: 'test/model',
            launchReasoning: 'medium',
            childEventCursor: 1,
            childLifecycleProjection: null,
            startedAt: null,
            terminalCompletedAt: null,
            terminalStatus: null,
            projectionVersion: 1,
        );

        $this->assertSame($child, $this->batch($child)->child());
    }

    /** A settled invocation still loads after a resume took its child over; only using it as one with a child fails. */
    public function testChildRefusesAnInvocationWithoutOne(): void
    {
        $batch = $this->batch(null);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Deferred invocation requires its reserved child.');

        $batch->child();
    }

    private function batch(?DeferredSubagentChildProjectionDTO $child): DeferredSubagentBatchProjectionDTO
    {
        return new DeferredSubagentBatchProjectionDTO(
            lifecycleId: 'batch',
            parentRunId: 'parent',
            parentTurnNo: 1,
            parentToolCallId: 'call',
            parentOrderIndex: 0,
            launchStatus: DeferredSubagentBatchLaunchStatusEnum::Launched,
            deliveredProgressRevision: 0,
            terminalCompletionEnqueuedAt: null,
            startedAt: null,
            deadlineAt: null,
            createdAt: new \DateTimeImmutable('2026-01-01T00:00:00Z'),
            projectionVersion: 1,
            child: $child,
        );
    }
}
