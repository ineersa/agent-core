<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle;

use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchCompletionDispatcher;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchCompletionService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressDeliveryService;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Durable deferred batch delivery orchestration: progress and terminal completion.
 */
final readonly class DeferredSubagentBatchLifecycleDeliveryService
{
    public function __construct(
        private DeferredSubagentBatchRepository $batchRepository,
        private DeferredSubagentBatchProgressDeliveryService $progressDelivery,
        private DeferredSubagentBatchCompletionService $completion,
        private DeferredSubagentBatchCompletionDispatcher $completionDispatcher,
    ) {
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function __invoke(DeliverDeferredSubagentBatchLifecycleMessage $message): void
    {
        $this->deliver($message->batchLifecycleId);
    }

    public function deliver(string $batchLifecycleId): void
    {
        $batch = $this->batchRepository->findByLifecycleId($batchLifecycleId);
        if (null === $batch || null !== $batch->terminalCompletionEnqueuedAt) {
            return;
        }

        // Resume may already have moved the sole child row to another invocation.
        if ($this->completionDispatcher->retryFrozenCompletion($batch)) {
            return;
        }

        // Route persisted interruption to the interruption path before natural completion
        if (null !== $batch->interruptionKind) {
            if (null === $batch->interruptionProgressEnqueuedAt) {
                $this->progressDelivery->emitForcedInterruptionProgress($batch, $batch->interruptionKind);
                $batch = $this->batchRepository->findByLifecycleId($batchLifecycleId);
                if (null === $batch?->interruptionProgressEnqueuedAt || null !== $batch->terminalCompletionEnqueuedAt) {
                    // Only owner consumption marks forced progress delivered. Its
                    // post-commit callback schedules lifecycle delivery again.
                    return;
                }
            }
            $this->completion->completeInterrupted($batch, $batch->interruptionKind);

            return;
        }

        if ($batch->aggregateProgressRevision > $batch->deliveredProgressRevision) {
            $this->progressDelivery->deliver($batch);
            $batch = $this->batchRepository->findByLifecycleId($batchLifecycleId);
            if (null === $batch || null !== $batch->terminalCompletionEnqueuedAt) {
                return;
            }
            if ($batch->aggregateProgressRevision > $batch->deliveredProgressRevision) {
                // The owner command is still queued. Consumption schedules
                // lifecycle delivery again after canonical progress commits.
                return;
            }
        }

        $this->completion->completeIfTerminal($batch);
    }
}
