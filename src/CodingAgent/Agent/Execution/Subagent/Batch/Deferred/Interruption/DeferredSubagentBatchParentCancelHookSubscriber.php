<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption;

use Ineersa\AgentCore\Contract\Extension\EssentialAfterTurnHookInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\DispatchLocalMetadataMessageDTO;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredSubagentBatchLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Application\Message\DTO\ClaimParentCancellationDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Psr\Log\LoggerInterface;

/**
 * A parent commit that enters Cancelling/Cancelled gives up the foreground children it still waits for.
 * The claim is part of that commit, so it survives a lost wake-up.
 */
final readonly class DeferredSubagentBatchParentCancelHookSubscriber implements EssentialAfterTurnHookInterface
{
    public function __construct(
        private DeferredSubagentBatchRepository $batchRepository,
        private DeferredSubagentBatchLifecycleService $lifecycle,
        private LoggerInterface $logger,
    ) {
    }

    public function prepareAfterTurnCommit(AfterTurnCommitHookContext $context): array
    {
        if (!\in_array($context->status, [RunStatus::Cancelling->value, RunStatus::Cancelled->value], true)) {
            return [];
        }

        $ended = $wakeUps = [];
        foreach ($this->batchRepository->findUnfinishedHeadersByParentRunId($context->runId) as $header) {
            if (null !== $header->backgroundedAt) {
                // Its call already has a result. The child keeps running under its own deadline.
                continue;
            }
            // Read before the parent's transaction opens. A child that ended before this commit keeps its own
            // outcome, also when its wake-up was lost or still waits in the queue behind this one.
            try {
                if ($this->lifecycle->childEnded($header->lifecycleId)) {
                    $ended[] = $header->lifecycleId;
                }
            } catch (\Throwable $exception) {
                // Intentional local degradation: a child log that cannot be read must not stop the parent's own
                // cancellation. Without a readable outcome the child counts as running and is cancelled.
                $this->logger->error('deferred_subagent_batch.parent_cancel_child_log_unreadable', [
                    'batch_lifecycle_id' => $header->lifecycleId,
                    'run_id' => $context->runId,
                    'session_id' => $context->runId,
                    'component' => 'agent.execution',
                    'event_type' => 'deferred_subagent_batch.parent_cancel_child_log_unreadable',
                    'exception_class' => $exception::class,
                    'error' => $exception->getMessage(),
                ]);
            }
            $wakeUps[] = new DeliverDeferredSubagentBatchLifecycleMessage($header->lifecycleId);
        }

        // The claim selects the invocations itself, inside the transaction. A tool worker can reserve one after the
        // look above; it needs no wake-up here, because its registration or the parent's next cancel commit sends one.
        return [new DispatchLocalMetadataMessageDTO(new ClaimParentCancellationDTO($context->runId, $ended)), ...$wakeUps];
    }
}
