<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Recovery;

use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredSubagentBatchLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatch;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Session\CanonicalToolInvocationReader;
use Psr\Log\LoggerInterface;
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
        private CanonicalToolInvocationReader $invocations,
        private ToolBatchStoreInterface $toolBatches,
        private DeferredToolCompletionRepositoryInterface $deferred,
        private LoggerInterface $logger,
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
            $this->restoreRegistration($batch);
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

    /**
     * The tool worker died between the launch and the registration of its call. The tool queue delivers such a call
     * again, but up to 0.4.4 it waited in a queue that no longer exists. Only the registration is missing.
     */
    private function restoreRegistration(DeferredSubagentBatch $batch): void
    {
        if (DeferredSubagentBatchLaunchStatusEnum::Launched !== $batch->launchStatus || null !== $this->deferred->status($batch->lifecycleId)) {
            return;
        }
        try {
            $invocation = $this->invocations->find($batch->parentRunId, $batch->parentToolCallId);
            $call = null === $invocation || $invocation->turnNo !== $batch->parentTurnNo ? null
                : $this->toolBatches->loadCall($batch->parentRunId, $invocation->turnNo, $invocation->stepId, $batch->parentToolCallId);
            if (null !== $call) {
                $this->deferred->registerPending(ToolCallResultFactory::correlationFromExecuteToolCall($call, $batch->lifecycleId));
            }
        } catch (\Throwable $exception) {
            // Intentional local degradation: one damaged call must not keep the session's worker from starting.
            $this->logger->error('deferred_subagent_batch.registration_restore_failed', [
                'batch_lifecycle_id' => $batch->lifecycleId,
                'run_id' => $batch->parentRunId,
                'session_id' => $batch->parentRunId,
                'tool_call_id' => $batch->parentToolCallId,
                'component' => 'agent.execution',
                'event_type' => 'deferred_subagent_batch.registration_restore_failed',
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
