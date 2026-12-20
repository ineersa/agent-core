<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Messenger;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\CodingAgent\Agent\Artifact\OwnedRunIdsProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;

/** Complete one snapshot before the first cursor wakeup; check one candidate per idle tick thereafter. */
final class PendingTransitionRecoverySubscriber
{
    /** @var list<string> */
    private array $ownedRuns = [];
    private int $ownedRunIndex = 0;

    public function __construct(
        private readonly PreparedTransitionEventStoreInterface $transitions,
        private readonly PendingTransitionRecovery $recovery,
        private readonly RunLockManager $locks,
        private readonly OwnedRunIdsProvider $ownership,
        #[Autowire('%env(HATFIELD_SESSION_ID)%')]
        private readonly string $sessionId,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[AsEventListener]
    public function onStarted(WorkerStartedEvent $event): void
    {
        if (\in_array('run_control', $event->getWorker()->getMetadata()->getTransportNames(), true)) {
            $this->ownedRuns = [];
            $this->ownedRunIndex = 0;
            foreach ($this->snapshot() as $runId) {
                $this->reconcilePendingTransition($runId);
            }
        }
    }

    #[AsEventListener]
    public function onRunning(WorkerRunningEvent $event): void
    {
        if ($event->isWorkerIdle() && \in_array('run_control', $event->getWorker()->getMetadata()->getTransportNames(), true)) {
            if ([] === $this->ownedRuns) {
                $this->ownedRuns = $this->snapshot();
            }
            $runId = $this->ownedRuns[$this->ownedRunIndex++] ?? null;
            if (null === $runId) {
                $this->ownedRuns = [];
                $this->ownedRunIndex = 0;

                return;
            }
            $this->reconcilePendingTransition($runId);
        }
    }

    /** @return list<string> */
    private function snapshot(): array
    {
        if ('' === trim($this->sessionId) || 'unknown' === $this->sessionId) {
            return [];
        }
        try {
            return $this->ownership->forOwner($this->sessionId);
        } catch (\Throwable $exception) {
            $this->logFailure($this->sessionId, $exception);

            return [];
        }
    }

    private function reconcilePendingTransition(string $runId): void
    {
        try {
            if (null === $this->transitions->verifiedPendingTransition($runId)) {
                return;
            }
            // Acquire the existing run lock. Never steal a live owner's work.
            $this->locks->synchronized($runId, function () use ($runId): void {
                $this->recovery->recover($runId);
            });
        } catch (\Throwable $exception) {
            $this->logFailure($runId, $exception);
        }
    }

    private function logFailure(string $runId, \Throwable $exception): void
    {
        $this->logger->warning('runtime.pending_transition_recovery_failed', [
            'component' => 'pending_transition_recovery',
            'event_type' => 'runtime.pending_transition_recovery_failed',
            'run_id' => $runId,
            'session_id' => $this->sessionId,
            'exception_class' => $exception::class,
            'exception_message' => $exception->getMessage(),
        ]);
    }
}
