<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation;

use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitEventSummary;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Recovery\RecoverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunEventProjector;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler(bus: 'agent.command.bus')]
final readonly class ObserveDeferredSubagentBatchChildTurnHandler
{
    public function __construct(
        private DeferredSubagentBatchRepository $batchRepository,
        private DeferredSubagentChildRepository $childRepository,
        private DeferredChildRunEventProjector $projector,
        private LoggerInterface $logger,
        private MessageBusInterface $commandBus,
    ) {
    }

    public function __invoke(ObserveDeferredSubagentBatchChildTurnMessage $message): void
    {
        $batch = $this->batchRepository->findEntityByLifecycleId($message->batchLifecycleId);
        if (null === $batch) {
            return;
        }

        // A timeout or parent cancellation settles the tool call before the child stops.
        $parentSettled = null !== $batch->terminalCompletionEnqueuedAt;
        if ($parentSettled && null === $batch->interruptionKind) {
            return;
        }

        $child = $this->childRepository->findEntityByBatchLifecycleAndIndex($message->batchLifecycleId, $message->batchIndex);
        if ($parentSettled && (null === $child || null !== $child->terminalStatus)) {
            return;
        }
        if (null === $child || $child->childRunId !== $message->childRunId) {
            $this->logger->warning('deferred_subagent_batch.child_turn_child_mismatch', [
                'batch_lifecycle_id' => $message->batchLifecycleId,
                'child_run_id' => $message->childRunId,
                'batch_index' => $message->batchIndex,
                'component' => 'agent.execution',
                'event_type' => 'deferred_subagent_batch.child_turn_child_mismatch',
            ]);

            return;
        }

        $cursor = $child->childEventCursor;
        $newEvents = $this->filterNewEvents($message->committedEvents, $cursor);
        if ([] === $newEvents) {
            if ($parentSettled) {
                return;
            }
            $this->enqueueDeliveryIfNeeded(
                $batch->lifecycleId,
                $batch->aggregateProgressRevision,
                $batch->deliveredProgressRevision,
                $this->childRepository->decodeChildLifecycleProjection($child->childLifecycleProjection),
            );

            return;
        }

        // A verified cut can skip unused allocation numbers, not canonical predecessors.
        $coversPrefix = isset($message->predecessorSequence)
            ? $message->predecessorSequence <= $cursor
            : $this->isContiguousFromCursor($newEvents, $cursor);
        if (!$coversPrefix) {
            $firstSeq = $newEvents[0]->seq;
            $this->logger->warning('deferred_subagent_batch.child_event_gap', [
                'batch_lifecycle_id' => $message->batchLifecycleId,
                'child_run_id' => $message->childRunId,
                'batch_index' => $message->batchIndex,
                'cursor' => $cursor,
                'received_first_seq' => $firstSeq,
                'component' => 'agent.execution',
                'event_type' => 'deferred_subagent_batch.child_event_gap',
            ]);
            $this->commandBus->dispatch(new RecoverDeferredSubagentBatchLifecycleMessage($message->batchLifecycleId));

            return;
        }

        $current = $this->childRepository->decodeChildLifecycleProjection($child->childLifecycleProjection)
            ?? new DeferredChildRunLifecycleProjectionDTO(
                childStatus: RunStatus::Running,
                childTurnNo: $message->turnNo,
                lastCommittedSeq: $cursor,
                model: $child->launchModel,
                reasoning: $child->launchReasoning,
                cacheInputTokens: 0 === $cursor ? 0 : null,
            );

        $updated = $this->projector->apply(
            current: $current,
            summaries: $newEvents,
            committedStatus: $message->committedStatus,
            committedTurnNo: $message->turnNo,
        );

        $bumpRevision = !$parentSettled && $updated->lastCommittedSeq > $cursor;

        $this->batchRepository->applyBatchChildLifecycleProjection(
            batchLifecycleId: $message->batchLifecycleId,
            batchIndex: $message->batchIndex,
            projection: $updated,
            childEventCursor: $updated->lastCommittedSeq,
            expectedChildProjectionVersion: $child->projectionVersion,
            expectedBatchProjectionVersion: $batch->projectionVersion,
            bumpAggregateRevision: $bumpRevision,
        );

        if (!$parentSettled) {
            $this->commandBus->dispatch(new DeliverDeferredSubagentBatchLifecycleMessage($message->batchLifecycleId));
        }
    }

    private function enqueueDeliveryIfNeeded(
        string $batchLifecycleId,
        int $aggregateRevision,
        int $deliveredRevision,
        ?DeferredChildRunLifecycleProjectionDTO $childProjection,
    ): void {
        $needsProgress = $aggregateRevision > $deliveredRevision;
        $needsTerminal = $childProjection?->childStatus->isTerminal() ?? false;

        if (!$needsProgress && !$needsTerminal) {
            return;
        }

        $this->commandBus->dispatch(new DeliverDeferredSubagentBatchLifecycleMessage($batchLifecycleId));
    }

    /**
     * @param list<AfterTurnCommitEventSummary> $events
     *
     * @return list<AfterTurnCommitEventSummary>
     */
    private function filterNewEvents(array $events, int $cursor): array
    {
        $out = [];
        foreach ($events as $event) {
            if ($event->seq <= $cursor) {
                continue;
            }
            $out[] = $event;
        }

        usort($out, static fn (AfterTurnCommitEventSummary $a, AfterTurnCommitEventSummary $b): int => $a->seq <=> $b->seq);

        return $out;
    }

    /**
     * @param list<AfterTurnCommitEventSummary> $events
     */
    private function isContiguousFromCursor(array $events, int $cursor): bool
    {
        $expected = $cursor + 1;
        foreach ($events as $event) {
            if ($event->seq !== $expected) {
                return false;
            }
            ++$expected;
        }

        return true;
    }
}
