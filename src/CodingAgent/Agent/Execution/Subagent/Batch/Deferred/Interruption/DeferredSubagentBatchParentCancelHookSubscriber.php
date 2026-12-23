<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption;

use Ineersa\AgentCore\Contract\Extension\EssentialAfterTurnHookInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\DispatchLocalMetadataMessageDTO;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Application\Message\DTO\ClaimParentCancellationDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;

/**
 * A parent commit that enters Cancelling/Cancelled gives up the foreground children it still waits for.
 * The claim is part of that commit, so it survives a lost wake-up.
 */
final readonly class DeferredSubagentBatchParentCancelHookSubscriber implements EssentialAfterTurnHookInterface
{
    public function __construct(
        private DeferredSubagentBatchRepository $batchRepository,
    ) {
    }

    public function prepareAfterTurnCommit(AfterTurnCommitHookContext $context): array
    {
        if (!\in_array($context->status, [RunStatus::Cancelling->value, RunStatus::Cancelled->value], true)) {
            return [];
        }

        $wakeUps = [];
        foreach ($this->batchRepository->findUnfinishedHeadersByParentRunId($context->runId) as $header) {
            if (null !== $header->backgroundedAt) {
                // Its call already has a result. The child keeps running under its own deadline.
                continue;
            }
            $wakeUps[] = new DeliverDeferredSubagentBatchLifecycleMessage($header->lifecycleId);
        }

        // The claim selects the invocations itself, inside the transaction. A tool worker can reserve one after the
        // look above; it needs no wake-up here, because its registration or the parent's next cancel commit sends one.
        return [new DispatchLocalMetadataMessageDTO(new ClaimParentCancellationDTO($context->runId)), ...$wakeUps];
    }
}
