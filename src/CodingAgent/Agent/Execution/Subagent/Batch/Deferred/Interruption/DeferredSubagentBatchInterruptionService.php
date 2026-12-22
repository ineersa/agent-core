<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption;

use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredSubagentBatchLifecycleDeliveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Recovery\DeferredSubagentBatchRecoveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Applies durable timeout/parent-cancel interruptions for deferred batches without polling parent or child RunStore.
 */
final readonly class DeferredSubagentBatchInterruptionService
{
    public function __construct(
        private DeferredSubagentBatchRepository $batchRepository,
        private DeferredSubagentBatchLifecycleDeliveryService $deliveryService,
        private AgentRunnerInterface $agentRunner,
        private DeferredToolCompletionRepositoryInterface $deferredToolCompletionRepository,
        private MessageBusInterface $commandBus,
        private LoggerInterface $logger,
        private DeferredSubagentBatchRecoveryService $recovery,
        private ClockInterface $clock,
    ) {
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function __invoke(InterruptDeferredSubagentBatchMessage $message): void
    {
        $this->interrupt($message->batchLifecycleId, $message->kind);
    }

    public function scheduleTimeout(string $batchLifecycleId, \DateTimeImmutable $deadlineAt): void
    {
        $delayMs = max(0, ($deadlineAt->getTimestamp() - $this->clock->now()->getTimestamp()) * 1000);
        $this->commandBus->dispatch(
            new InterruptDeferredSubagentBatchMessage($batchLifecycleId, DeferredSubagentInterruptionKindEnum::Timeout),
            $delayMs > 0 ? [new DelayStamp($delayMs)] : [],
        );
    }

    public function interrupt(string $batchLifecycleId, DeferredSubagentInterruptionKindEnum $kind): void
    {
        $projection = $this->batchRepository->findByLifecycleId($batchLifecycleId);
        if (null === $projection || null !== $projection->terminalCompletionEnqueuedAt) {
            return;
        }
        if (null !== $projection->completionSource) {
            $this->deliveryService->deliver($batchLifecycleId);

            return;
        }

        if (DeferredSubagentInterruptionKindEnum::Timeout === $kind && $projection->deadlineAt?->getTimestamp() > $this->clock->now()->getTimestamp()) {
            $this->scheduleTimeout($batchLifecycleId, $projection->deadlineAt);

            return;
        }

        $projection = $this->claimInterruption($batchLifecycleId, $kind);
        if (null === $projection || null !== $projection->terminalCompletionEnqueuedAt) {
            return;
        }
        $effectiveKind = $projection->interruptionKind;
        if (null === $effectiveKind) {
            $this->deliveryService->deliver($batchLifecycleId);

            return;
        }

        // Children may already be launched before parent tool registration.
        // Cancel them immediately on parent-cancel/timeout intent; completion
        // still waits for deferred registration so the parent tool can finish.
        $this->cancelStartedChildren($projection, $effectiveKind);
        if (null === $this->deferredToolCompletionRepository->status($batchLifecycleId)) {
            $this->logger->info('deferred_subagent_batch.interruption_waiting_for_registration', [
                'batch_lifecycle_id' => $batchLifecycleId,
                'kind' => $effectiveKind->value,
                'component' => 'agent.execution',
                'event_type' => 'deferred_subagent_batch.interruption_waiting_for_registration',
            ]);

            return;
        }

        $this->deliveryService->deliver($batchLifecycleId);
    }

    /** No sends: parent cancellation also claims intent in the owner transaction. */
    public function claimInterruption(string $batchLifecycleId, DeferredSubagentInterruptionKindEnum $kind): ?DeferredSubagentBatchProjectionDTO
    {
        // A committed child may have lost its observation or be behind us in the FIFO.
        $this->recovery->reconcileChildren($batchLifecycleId);
        $projection = $this->batchRepository->findByLifecycleId($batchLifecycleId);
        if (null === $projection || null !== $projection->interruptionKind || null !== $projection->completionSource || null !== $projection->terminalCompletionEnqueuedAt
            || array_all($projection->children, static fn ($child): bool => true === $child->childLifecycleProjection?->childStatus->isTerminal())) {
            return $projection;
        }

        $this->batchRepository->persistInterruptionIntent(
            batchLifecycleId: $batchLifecycleId,
            kind: $kind,
            requestedAt: $this->clock->now(),
            expectedProjectionVersion: $projection->projectionVersion,
        );

        return $this->batchRepository->findByLifecycleId($batchLifecycleId);
    }

    private function cancelStartedChildren(
        DeferredSubagentBatchProjectionDTO $projection,
        DeferredSubagentInterruptionKindEnum $effectiveKind,
    ): void {
        $cancelReason = match ($effectiveKind) {
            DeferredSubagentInterruptionKindEnum::Timeout => 'Subagent timed out.',
            DeferredSubagentInterruptionKindEnum::ParentCancelled => 'Parent run cancelled subagent tool.',
        };

        foreach ($projection->children as $child) {
            if (DeferredSubagentChildLaunchStatusEnum::Failed === $child->launchStatus
                || true === $child->childLifecycleProjection?->childStatus->isTerminal()) {
                continue;
            }

            $this->agentRunner->cancel($child->childRunId, $cancelReason);
        }
    }
}
