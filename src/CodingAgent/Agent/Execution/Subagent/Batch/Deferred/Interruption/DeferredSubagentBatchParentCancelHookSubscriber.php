<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption;

use Ineersa\AgentCore\Contract\Extension\EssentialAfterTurnHookInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\DispatchLocalMetadataMessageDTO;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Application\Message\DeferredAfterTurnCoordinationDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;

/**
 * After a parent run commit enters Cancelling/Cancelled, enqueue durable parent-cancel interruptions
 * for the foreground children it still waits for. No RunStore reads.
 */
final readonly class DeferredSubagentBatchParentCancelHookSubscriber implements EssentialAfterTurnHookInterface
{
    public function __construct(
        private DeferredSubagentBatchRepository $batchRepository,
    ) {
    }

    public function prepareAfterTurnCommit(AfterTurnCommitHookContext $context, int $predecessorSequence): array
    {
        if (!\in_array($context->status, [RunStatus::Cancelling->value, RunStatus::Cancelled->value], true)) {
            return [];
        }

        $actions = [];
        foreach ($this->batchRepository->findUnfinishedHeadersByParentRunId($context->runId) as $batch) {
            if (null !== $batch->backgroundedAt) {
                // Its call already has a result. The child keeps running under its own deadline.
                continue;
            }
            $interrupt = new InterruptDeferredSubagentBatchMessage($batch->lifecycleId, DeferredSubagentInterruptionKindEnum::ParentCancelled);
            $actions[] = new DispatchLocalMetadataMessageDTO(new DeferredAfterTurnCoordinationDTO($context->runId, $predecessorSequence, $interrupt));
            $actions[] = $interrupt;
        }

        return $actions;
    }
}
