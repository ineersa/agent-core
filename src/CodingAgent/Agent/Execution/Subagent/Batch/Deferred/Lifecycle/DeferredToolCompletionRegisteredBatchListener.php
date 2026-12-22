<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle;

use Ineersa\AgentCore\Domain\Event\DeferredToolCompletionRegisteredEvent;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption\DeferredSubagentBatchInterruptionService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption\InterruptDeferredSubagentBatchMessage;
use Ineersa\CodingAgent\Application\Message\DTO\BackgroundChildInvocationDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsEventListener(event: DeferredToolCompletionRegisteredEvent::class)]
final readonly class DeferredToolCompletionRegisteredBatchListener
{
    public function __construct(
        private DeferredSubagentBatchRepository $batchRepository,
        private MessageBusInterface $commandBus,
        private DeferredSubagentBatchInterruptionService $interruptions,
    ) {
    }

    public function __invoke(DeferredToolCompletionRegisteredEvent $event): void
    {
        $correlation = $event->correlation;
        $batch = $this->batchRepository->findByParentRunAndToolCall($correlation->runId, $correlation->toolCallId);
        if ($batch?->lifecycleId !== $correlation->deferredId) {
            return;
        }

        $this->commandBus->dispatch(new DeliverDeferredSubagentBatchLifecycleMessage($batch->lifecycleId));

        // Re-dispatch interruption intent if already persisted
        if (null !== $batch->interruptionKind) {
            $this->commandBus->dispatch(new InterruptDeferredSubagentBatchMessage($batch->lifecycleId, $batch->interruptionKind));

            return;
        }

        if (true === ($correlation->arguments['backgrounded'] ?? false)) {
            // Registration must precede owner admission; the owner rechecks
            // terminal races before acknowledging this exact invocation.
            $this->commandBus->dispatch(new BackgroundChildInvocationDTO($correlation->runId, $batch->lifecycleId, $correlation->toolCallId));
        }

        if (null !== $batch->deadlineAt) {
            $this->interruptions->scheduleTimeout($batch->lifecycleId, $batch->deadlineAt);
        }
    }
}
