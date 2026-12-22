<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunEventStoreFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchCompletionDispatcher;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchCompletionService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressDeliveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunEventProjector;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Moves one invocation as far as its stored facts allow: the child's event log, the deadline, a claimed
 * interruption and the registration of the waiting tool call.
 *
 * Every wake-up is the same message, so a repeated, early or late one is harmless.
 */
final readonly class DeferredSubagentBatchLifecycleService
{
    public function __construct(
        private DeferredSubagentBatchRepository $batchRepository,
        private AgentChildRunEventStoreFactory $childEventStoreFactory,
        private DeferredChildRunEventProjector $projector,
        private AgentRunnerInterface $agentRunner,
        private DeferredToolCompletionRepositoryInterface $deferredToolCompletionRepository,
        private DeferredSubagentBatchProgressDeliveryService $progressDelivery,
        private DeferredSubagentBatchCompletionService $completion,
        private DeferredSubagentBatchCompletionDispatcher $completionDispatcher,
        private MessageBusInterface $commandBus,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function __invoke(DeliverDeferredSubagentBatchLifecycleMessage $message): void
    {
        $this->advance($message->batchLifecycleId);
    }

    public function scheduleTimeout(string $batchLifecycleId, \DateTimeImmutable $deadlineAt): void
    {
        $delayMs = max(0, ($deadlineAt->getTimestamp() - $this->clock->now()->getTimestamp()) * 1000);
        $this->commandBus->dispatch(new DeliverDeferredSubagentBatchLifecycleMessage($batchLifecycleId), $delayMs > 0 ? [new DelayStamp($delayMs)] : []);
    }

    public function advance(string $batchLifecycleId): void
    {
        $batch = $this->readChildLog($batchLifecycleId);
        if (null === $batch || null !== $batch->terminalCompletionEnqueuedAt || DeferredSubagentBatchLaunchStatusEnum::Failed === $batch->launchStatus) {
            return;
        }

        // A frozen outcome is final, and a resume may already have taken over the child row.
        if (null === $batch->completionSource && true !== $batch->child()->childLifecycleProjection?->childStatus->isTerminal()) {
            if (null === $batch->interruptionKind && null !== $batch->deadlineAt && $batch->deadlineAt->getTimestamp() <= $this->clock->now()->getTimestamp()) {
                $this->batchRepository->claimInterruption($batchLifecycleId, DeferredSubagentInterruptionKindEnum::Timeout);
                $batch = $this->batchRepository->findByLifecycleId($batchLifecycleId)
                    ?? throw new \RuntimeException('Deferred subagent invocation disappeared while it was interrupted.');
            }
            if (null !== $batch->interruptionKind) {
                // Not delayed until registration: the child may already run before its tool call is registered.
                $this->agentRunner->cancel($batch->child()->childRunId, match ($batch->interruptionKind) {
                    DeferredSubagentInterruptionKindEnum::Timeout => 'Subagent timed out.',
                    DeferredSubagentInterruptionKindEnum::ParentCancelled => 'Parent run cancelled subagent tool.',
                });
            }
        }

        // Nothing can be delivered to an unregistered call. Its registration sends the next wake-up.
        if (null === $this->deferredToolCompletionRepository->status($batchLifecycleId)
            || $this->completionDispatcher->retryFrozenCompletion($batch)) {
            return;
        }

        $progress = $this->progressDelivery->deliver($batch);
        // A claimed interruption wins over an outcome the child reaches later.
        if (null !== $batch->interruptionKind) {
            $this->completion->completeInterrupted($batch, $batch->interruptionKind, $progress);
        } else {
            $this->completion->completeIfTerminal($batch, $progress);
        }
    }

    /** Whether the child's event log says that it ended. Only reads. */
    public function childEnded(string $batchLifecycleId): bool
    {
        $batch = $this->batchRepository->findByLifecycleId($batchLifecycleId);

        return null !== $batch?->child && true === ($this->projectChildLog($batch, $batch->child) ?? $batch->child->childLifecycleProjection)?->childStatus->isTerminal();
    }

    /**
     * Brings the child projection up to the end of the child's event log, its only source.
     *
     * An invocation settled by an interruption keeps following its child until that child stops.
     */
    private function readChildLog(string $batchLifecycleId): ?DeferredSubagentBatchProjectionDTO
    {
        $batch = $this->batchRepository->findByLifecycleId($batchLifecycleId);
        $child = $batch?->child;
        $projection = null === $child ? null : $this->projectChildLog($batch, $child);
        if (null === $projection) {
            return $batch;
        }

        $this->batchRepository->applyBatchChildLifecycleProjection(
            batchLifecycleId: $batchLifecycleId,
            projection: $projection,
            expectedChildProjectionVersion: $child->projectionVersion,
            expectedBatchProjectionVersion: $batch->projectionVersion,
        );

        return $this->batchRepository->findByLifecycleId($batchLifecycleId);
    }

    /** Null when the stored projection is already up to date. */
    private function projectChildLog(DeferredSubagentBatchProjectionDTO $batch, DeferredSubagentChildProjectionDTO $child): ?DeferredChildRunLifecycleProjectionDTO
    {
        if (null !== $child->terminalStatus) {
            return null;
        }
        $events = $this->childEventStoreFactory->create($batch->parentRunId, $child->childRunId, $child->artifactId)->readAfterSeq($child->childEventCursor);

        return [] === $events ? null : $this->projector->apply($child->childLifecycleProjection ?? new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Running,
            childTurnNo: 0,
            lastCommittedSeq: $child->childEventCursor,
            model: $child->launchModel,
            reasoning: $child->launchReasoning,
            cacheInputTokens: 0 === $child->childEventCursor ? 0 : null,
        ), $events);
    }
}
