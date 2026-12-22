<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress;

use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeEventSinkInterface;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Shows the state of a child on the card of its parent's tool call.
 *
 * Progress is transient and never stored. The final snapshot is stored with the tool result instead.
 */
final readonly class DeferredSubagentBatchProgressDeliveryService
{
    public function __construct(
        private DeferredSubagentBatchProgressSnapshotFactory $snapshotFactory,
        private NormalizerInterface $normalizer,
        private RuntimeEventSinkInterface $transientSink,
        private bool $streamCommittedEventsToStdout,
        private DeferredSubagentBatchRepository $batches,
    ) {
    }

    /** @return array<string, mixed> the snapshot that was shown */
    public function deliver(DeferredSubagentBatchProjectionDTO $batch): array
    {
        $progress = $this->snapshot($batch);

        if ($this->streamCommittedEventsToStdout) {
            $this->transientSink->emit(new RuntimeEvent(
                type: RuntimeEventTypeEnum::ToolExecutionOutputDelta->value,
                runId: $batch->parentRunId,
                seq: 0,
                payload: [
                    'tool_call_id' => $batch->parentToolCallId,
                    'delta' => '',
                    'order_index' => $batch->parentOrderIndex,
                    'subagent_progress' => $progress,
                ],
            ));
        }

        return $progress;
    }

    /**
     * For a call that the cancelled run answered itself, so without a snapshot.
     *
     * @return array<string, mixed>|null null when the child's row describes a later call, or the call has no child
     */
    public function snapshotOfCall(string $parentRunId, string $toolCallId): ?array
    {
        $batch = $this->batches->findByParentRunAndToolCall($parentRunId, $toolCallId);
        if (null === $batch?->child || $batch->lifecycleId !== $this->batches->findLatestOfChild($batch->child->childRunId)?->lifecycleId) {
            return null;
        }

        return $this->snapshot($batch);
    }

    /** @return array<string, mixed> */
    private function snapshot(DeferredSubagentBatchProjectionDTO $batch): array
    {
        /** @var array<string, mixed> $progress */
        $progress = $this->normalizer->normalize($this->snapshotFactory->build($batch), null, [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);

        return $progress;
    }
}
