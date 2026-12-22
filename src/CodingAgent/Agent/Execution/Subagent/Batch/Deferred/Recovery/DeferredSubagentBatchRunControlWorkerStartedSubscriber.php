<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Recovery;

use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredSubagentBatchLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * On run_control worker start, wake the unfinished invocations for this controller session only, and the settled
 * ones whose child was still running or stopping: the wake-up that records its end can be lost as well.
 */
#[AsEventListener(event: WorkerStartedEvent::class)]
final readonly class DeferredSubagentBatchRunControlWorkerStartedSubscriber
{
    public function __construct(
        private DeferredSubagentBatchRepository $batchRepository,
        private MessageBusInterface $commandBus,
        #[Autowire('%env(HATFIELD_SESSION_ID)%')]
        private string $sessionId,
        private DeferredSubagentBatchLifecycleService $lifecycle,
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
            $this->commandBus->dispatch(new DeliverDeferredSubagentBatchLifecycleMessage($batch->lifecycleId));
            // A queued timer survives a restart, except one an older release queued as a message that no longer
            // exists. A second timer is harmless.
            if (null !== $batch->deadlineAt) {
                $this->lifecycle->scheduleTimeout($batch->lifecycleId, $batch->deadlineAt);
            }
        }
        foreach ($this->batchRepository->findSettledHeadersWithUnfinishedChildren($sessionId) as $batch) {
            $this->commandBus->dispatch(new DeliverDeferredSubagentBatchLifecycleMessage($batch->lifecycleId));
        }
    }
}
