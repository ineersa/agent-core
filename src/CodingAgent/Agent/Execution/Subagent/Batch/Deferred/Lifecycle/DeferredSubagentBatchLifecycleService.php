<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle;

use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\AgentResumeCommandReader;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchCompletionService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressDeliveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunEventProjector;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Agent\Execution\SubagentCommandPolicy;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Session\CanonicalToolInvocationReader;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Psr\Log\LoggerInterface;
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
        private DeferredSubagentChildRepository $childRepository,
        private SessionRunEventStore $eventStore,
        private DeferredChildRunEventProjector $projector,
        private DeferredToolCompletionRepositoryInterface $deferredToolCompletionRepository,
        private DeferredSubagentBatchProgressDeliveryService $progressDelivery,
        private DeferredSubagentBatchCompletionService $completion,
        private CanonicalToolInvocationReader $invocations,
        private ToolBatchStoreInterface $toolBatches,
        private MessageBusInterface $commandBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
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
        // Up to 0.4.4 a resume took over the child's row, so an invocation of that time can be without one.
        if (null === $batch?->child || DeferredSubagentBatchLaunchStatusEnum::Failed === $batch->launchStatus) {
            return;
        }
        if (null !== $batch->terminalCompletionEnqueuedAt) {
            // An interrupted call does not wait for its child to stop. The cancel can be lost, or arrive before the
            // child's start.
            $this->cancelInterrupted($batch);

            return;
        }

        if (true !== $batch->child()->childLifecycleProjection?->childStatus->isTerminal()) {
            if (null === $batch->interruptionKind && $this->isOverdue($batch)) {
                $this->batchRepository->claimInterruption($batchLifecycleId, DeferredSubagentInterruptionKindEnum::Timeout);
                $batch = $this->batchRepository->findByLifecycleId($batchLifecycleId)
                    ?? throw new \RuntimeException('Deferred subagent invocation disappeared while it was interrupted.');
            }
            // Not delayed until registration: the child may already run before its tool call is registered.
            $this->cancelInterrupted($batch);
        }

        // Nothing can be delivered to an unregistered call. Its registration sends the next wake-up. A call whose worker
        // died can also get a result of its own, such as the one of a cancelled parent. It never registers then, and
        // only the outcome is left to record.
        if (null === $this->deferredToolCompletionRepository->status($batchLifecycleId)
            && ($this->awaitsRegistration($batch) || $this->failAbandonedReservation($batch))) {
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

    /**
     * A call that failed before it reached its child normally records that itself. When that write failed too, the
     * reservation stays, and the child looks busy. Nothing continues it once the parent's step is over.
     */
    public function failAbandonedReservation(DeferredSubagentBatchProjectionDTO $batch): bool
    {
        if (DeferredSubagentBatchLaunchStatusEnum::Reserved !== $batch->launchStatus || null !== $batch->interruptionKind
            || null !== $this->deferredToolCompletionRepository->status($batch->lifecycleId) || $this->awaitsRegistration($batch)) {
            return false;
        }
        // The message can have been sent before the call failed. A child that already works keeps its invocation, whose
        // launch its next wake-up records. A continuation that still waits in the mailbox is refused after the failure.
        $child = $batch->child();
        $state = $this->childState($child, $batch->lifecycleId);
        if ($state->lastCommittedSeq > $child->childEventCursor && RunStatus::Queued !== $state->childStatus) {
            return false;
        }
        $this->batchRepository->applyLaunchFailure($batch->lifecycleId);

        return true;
    }

    /**
     * The state of the child at the end of its event log: the stored one plus the events after it. Only reads.
     *
     * For a resume the child has not started, what it did before it took that task does not count.
     */
    public function childState(DeferredSubagentChildProjectionDTO $child, ?string $lifecycleId = null): DeferredChildRunLifecycleProjectionDTO
    {
        $stored = $child->childLifecycleProjection ?? new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Running,
            childTurnNo: 0,
            lastCommittedSeq: $child->childEventCursor,
            model: $child->launchModel,
            reasoning: $child->launchReasoning,
            cacheInputTokens: 0 === $child->childEventCursor ? 0 : null,
        );
        $events = $this->eventStore->readAfterSeq($child->childRunId, $child->childEventCursor);
        if (null !== $lifecycleId && RunStatus::Queued === $stored->childStatus) {
            $task = AgentResumeCommandReader::commandKey($child->childRunId, $lifecycleId);
            $answer = array_find_key($events, static fn (RunEvent $event): bool => $task === ($event->payload['idempotency_key'] ?? null)
                && \in_array($event->type, [RunEventTypeEnum::AgentCommandApplied->value, RunEventTypeEnum::AgentCommandRejected->value], true));
            $events = null === $answer ? [] : \array_slice($events, $answer);
            // A child that is stopped rejects the task it did not start. The resume ends with it, but takes nothing else.
            // Outside cancellation a direct refusal will not be followed by a cancelled AgentEnd,
            // so fail the resume immediately with the refusal reason instead of waiting for its deadline.
            if (RunEventTypeEnum::AgentCommandRejected->value === ($events[0] ?? null)?->type) {
                $rejected = $events[0];
                $end = array_find($events, static fn (RunEvent $event): bool => RunEventTypeEnum::AgentEnd->value === $event->type && 'cancelled' === ($event->payload['reason'] ?? null));
                if (null !== $end) {
                    $events = [$end];
                } elseif (\is_array($rejected->payload['message'] ?? null) && true !== ($rejected->payload['cancelling'] ?? false)) {
                    $reason = \is_string($rejected->payload['reason'] ?? null) && '' !== trim($rejected->payload['reason'])
                        ? trim($rejected->payload['reason'])
                        : 'Resume command was rejected.';
                    $events = [new RunEvent($rejected->runId, $rejected->seq, $rejected->turnNo, RunEventTypeEnum::AgentEnd->value, ['reason' => 'failed', 'error' => $reason], $rejected->createdAt)];
                } else {
                    $events = [];
                }
            }
        }

        return [] === $events ? $stored : $this->projector->apply($stored, $events);
    }

    /**
     * The parent's current step still contains the call and it has no result yet, so its worker, or a redelivery, can
     * register it. A call that got a result stays in the step until the calls beside it have theirs.
     */
    private function awaitsRegistration(DeferredSubagentBatchProjectionDTO $batch): bool
    {
        $call = $this->invocations->find($batch->parentRunId, $batch->parentToolCallId);

        return $call?->turnNo === $batch->parentTurnNo
            && !isset($this->toolBatches->loadSchedule($batch->parentRunId, $call->turnNo, $call->stepId)?->completedIds[$batch->parentToolCallId]);
    }

    private function isOverdue(DeferredSubagentBatchProjectionDTO $batch): bool
    {
        return null !== $batch->deadlineAt && $batch->deadlineAt->getTimestamp() <= $this->clock->now()->getTimestamp();
    }

    private function cancelInterrupted(DeferredSubagentBatchProjectionDTO $batch): void
    {
        $status = $batch->child()->childLifecycleProjection?->childStatus;
        // A child that has not started its resume rejects a cancel; its start is the next wake-up. A child that
        // already cancels needs no second one. Either answer is an event, so it would wake us to cancel again.
        if (null === $batch->interruptionKind || true === $status?->isTerminal() || \in_array($status, [RunStatus::Queued, RunStatus::Cancelling], true)) {
            return;
        }
        $childRunId = $batch->child()->childRunId;
        $stepId = \sprintf('cancel-%s-%d', $batch->lifecycleId, hrtime(true));
        $this->commandBus->dispatch(new ApplyCommand($childRunId, 0, $stepId, 1, hash('sha256', $childRunId.'|'.$stepId), CoreCommandKind::Cancel, [
            'reason' => match ($batch->interruptionKind) {
                DeferredSubagentInterruptionKindEnum::Timeout => 'Subagent timed out.',
                DeferredSubagentInterruptionKindEnum::ParentCancelled => 'Parent run cancelled subagent tool.',
            },
            SubagentCommandPolicy::INVOCATION => $batch->lifecycleId,
        ]));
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
        if (null === $child || null !== $child->terminalStatus) {
            return $batch;
        }
        try {
            $projection = $this->childState($child, $batchLifecycleId);
        } catch (\Throwable $exception) {
            if (null !== $batch->terminalCompletionEnqueuedAt || (null === $batch->interruptionKind && !$this->isOverdue($batch))) {
                throw $exception;
            }
            // Intentional local degradation: the call ends by its interruption, whatever the child did. The stored
            // projection is enough for that, and a log that stays unreadable must not keep the parent waiting.
            $this->logger->error('deferred_subagent_batch.interrupted_child_log_unreadable', [
                'batch_lifecycle_id' => $batchLifecycleId,
                'run_id' => $batch->parentRunId,
                'session_id' => $batch->parentRunId,
                'child_run_id' => $child->childRunId,
                'component' => 'agent.execution',
                'event_type' => 'deferred_subagent_batch.interrupted_child_log_unreadable',
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return $batch;
        }
        // Until a resume starts, the row keeps what the child ended with, also when the child refused a command.
        if ($projection->lastCommittedSeq === $child->childEventCursor || RunStatus::Queued === $projection->childStatus) {
            return $batch;
        }
        // The child belongs to its latest invocation. The write checks that too; an earlier one stops here on its retry.
        if ($batchLifecycleId !== $this->childRepository->findLatestLifecycleId($child->childRunId)) {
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
}
