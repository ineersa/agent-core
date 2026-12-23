<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle;

use Ineersa\AgentCore\Domain\Event\DeferredToolCompletionRegisteredEvent;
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
        private DeferredSubagentBatchLifecycleService $lifecycle,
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

        if (null !== $batch->interruptionKind) {
            return;
        }
        // First: once the call is in the background, a redelivery after a crash no longer gets here.
        if (null !== $batch->deadlineAt) {
            $this->lifecycle->scheduleTimeout($batch->lifecycleId, $batch->deadlineAt);
        }
        if (true === ($correlation->arguments['backgrounded'] ?? false)) {
            // Registration must precede owner admission; the owner rechecks
            // terminal races before acknowledging this exact invocation.
            $this->commandBus->dispatch(new BackgroundChildInvocationDTO($correlation->runId, $batch->lifecycleId, $correlation->toolCallId));
        }
    }
}
