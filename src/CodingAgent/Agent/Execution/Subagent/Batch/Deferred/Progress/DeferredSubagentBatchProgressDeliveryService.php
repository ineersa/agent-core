<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress;

use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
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
    ) {
    }

    /** @return array<string, mixed> the snapshot that was shown */
    public function deliver(DeferredSubagentBatchProjectionDTO $batch): array
    {
        /** @var array<string, mixed> $progress */
        $progress = $this->normalizer->normalize($this->snapshotFactory->build($batch), null, [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);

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
}
