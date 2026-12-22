<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Recovery;

use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption\DeferredSubagentBatchInterruptionService;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * On run_control worker start, reconcile unfinished deferred batch rows for this controller session only.
 */
#[AsEventListener(event: WorkerStartedEvent::class)]
final readonly class DeferredSubagentBatchRunControlWorkerStartedSubscriber
{
    public function __construct(
        private DeferredSubagentBatchRepository $batchRepository,
        private DeferredToolCompletionRepositoryInterface $deferredToolCompletionRepository,
        private MessageBusInterface $commandBus,
        #[Autowire('%env(HATFIELD_SESSION_ID)%')]
        private string $sessionId,
        private DeferredSubagentBatchInterruptionService $interruptions,
    ) {
    }

    public function __invoke(WorkerStartedEvent $event): void
    {
        if (!\in_array('run_control', $event->getWorker()->getMetadata()->getTransportNames(), true)) {
            return;
        }

        $sessionId = trim($this->sessionId);
        if ('' === $sessionId || 'unknown' === $sessionId) {
            return;
        }

        foreach ($this->batchRepository->findUnfinishedHeadersByParentRunId($sessionId) as $batch) {
            // Recovery dispatches an interruption this row already claimed.
            $this->commandBus->dispatch(new RecoverDeferredSubagentBatchLifecycleMessage($batch->lifecycleId));

            if (null !== $batch->interruptionKind || null === $batch->deadlineAt) {
                continue;
            }

            if (null === $batch->backgroundedAt && DeferredToolCompletionStatusEnum::Pending !== $this->deferredToolCompletionRepository->status($batch->lifecycleId)) {
                continue;
            }

            $this->interruptions->scheduleTimeout($batch->lifecycleId, $batch->deadlineAt);
        }
    }
}
