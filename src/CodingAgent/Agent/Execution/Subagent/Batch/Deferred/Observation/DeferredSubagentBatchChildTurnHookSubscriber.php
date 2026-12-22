<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation;

use Ineersa\AgentCore\Contract\Extension\EssentialAfterTurnHookInterface;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;

/** A committed child event wakes the invocation that runs this child. */
final readonly class DeferredSubagentBatchChildTurnHookSubscriber implements EssentialAfterTurnHookInterface
{
    public function __construct(
        private DeferredSubagentChildRepository $childRepository,
    ) {
    }

    public function prepareAfterTurnCommit(AfterTurnCommitHookContext $context): array
    {
        $lifecycleId = [] === $context->events ? null : $this->childRepository->findLatestLifecycleId($context->runId);

        return null === $lifecycleId ? [] : [new DeliverDeferredSubagentBatchLifecycleMessage($lifecycleId)];
    }
}
