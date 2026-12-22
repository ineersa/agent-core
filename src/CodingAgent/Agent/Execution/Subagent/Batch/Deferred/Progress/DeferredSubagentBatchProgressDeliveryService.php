<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress;

use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Progress\SubagentProgressEventAppender;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;

/**
 * Submit canonical snapshots to the owner and deliver controller transient snapshots.
 * Only consumed snapshots advance delivery markers; payload assembly stays separate.
 */
final readonly class DeferredSubagentBatchProgressDeliveryService
{
    public function __construct(
        private DeferredSubagentBatchRepository $batchRepository,
        private DeferredSubagentBatchProgressSnapshotFactory $snapshotFactory,
        private SubagentProgressEventAppender $progressEventAppender,
        private DeferredSubagentBatchIdentityFactory $identities,
    ) {
    }

    /**
     * Submit a forced interruption snapshot for owner-side once-only consumption.
     *
     * Timeout/parent-cancel produces the child's flat progress payload.
     * Owner consumption either commits progress or retires a superseded destination.
     */
    public function emitForcedInterruptionProgress(
        DeferredSubagentBatchProjectionDTO $batch,
        DeferredSubagentInterruptionKindEnum $kind,
    ): void {
        $this->appendProgress($batch, $this->snapshotFactory->buildSingleForcedPayload($batch, $kind), $kind);
    }

    public function deliver(DeferredSubagentBatchProjectionDTO $batch): void
    {
        if ($this->appendProgress($batch, $this->snapshotFactory->buildNormalPayload($batch))) {
            $this->markDeliveredRevision($batch);
        }
    }

    private function appendProgress(DeferredSubagentBatchProjectionDTO $batch, SubagentProgressSnapshotDTO $payload, ?DeferredSubagentInterruptionKindEnum $kind = null): bool
    {
        return $this->progressEventAppender->append(
            parentRunId: $batch->parentRunId,
            parentTurnNo: $batch->parentTurnNo,
            parentToolCallId: $batch->parentToolCallId,
            parentOrderIndex: $batch->parentOrderIndex,
            toolName: $this->identities->launchToolName($batch->parentRunId, $batch->parentToolCallId, $payload->agentRunId),
            progress: $payload,
            lifecycleId: $batch->lifecycleId,
            revision: $batch->aggregateProgressRevision,
            interruptionKind: $kind?->value,
        );
    }

    private function markDeliveredRevision(DeferredSubagentBatchProjectionDTO $batch): void
    {
        $current = $this->batchRepository->findEntityByLifecycleId($batch->lifecycleId)
            ?? throw new \RuntimeException('Deferred subagent batch disappeared during progress delivery.');
        if ($current->deliveredProgressRevision >= $batch->aggregateProgressRevision) {
            return;
        }

        $this->batchRepository->markDeliveredProgressRevision(
            batchLifecycleId: $batch->lifecycleId,
            deliveredProgressRevision: $batch->aggregateProgressRevision,
            expectedProjectionVersion: $current->projectionVersion,
        );
    }
}
