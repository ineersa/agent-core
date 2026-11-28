<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Messenger;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Exception\RunContextNotLoadedException;
use Ineersa\AgentCore\Contract\Replay\RunStateRebuilderInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Domain\Message\AbstractAgentBusMessage;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\ApplyShellCommand;
use Ineersa\AgentCore\Domain\Message\StartRun;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunDirectory;
use Ineersa\CodingAgent\Agent\Execution\AgentResumeCommandReader;
use Ineersa\CodingAgent\Application\AgentCommunication\DTO\CompleteSubmissionDTO;
use Ineersa\CodingAgent\Application\Message\AttachRun;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Application\Message\RepairSession;
use Ineersa\CodingAgent\Application\Message\SelectHistoryEntry;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/** Explicit acquisition/recovery before owner consumption, never on producer dispatch. */
final readonly class OwnerRunInitializationMiddleware implements MiddlewareInterface
{
    public function __construct(
        private ActiveRunContextInterface $registry,
        private EventStoreInterface $events,
        private RunStateRebuilderInterface $replay,
        private HatfieldSessionStore $sessions,
        private AgentChildRunDirectory $children,
        private RunLockManager $locks,
        private LoggerInterface $logger,
        private AgentArtifactRegistry $artifacts,
        private PendingTransitionRecovery $transitionRecovery,
        private RunOperationalStatusReaderInterface $operationalStatus,
        private AgentResumeCommandReader $resumeCommands,
        private ?RunTracer $tracer = null,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $received = $envelope->last(ReceivedStamp::class);
        if (null === $received || 'run_control' !== $received->getTransportName()) {
            return $stack->next()->handle($envelope, $stack);
        }
        $message = $envelope->getMessage();
        $runId = match (true) {
            $message instanceof AbstractAgentBusMessage => $message->runId(),
            $message instanceof AttachRun, $message instanceof RepairSession, $message instanceof SelectHistoryEntry => $message->runId,
            default => null,
        };
        if (null === $runId) {
            return $stack->next()->handle($envelope, $stack);
        }

        $consume = fn (): Envelope => $this->locks->synchronized($runId, function () use ($runId, $message, $envelope, $stack): Envelope {
            // Attach prepares state and display together before applying its policy.
            // Other maintenance performs recovery inside its response boundary.
            if (!$message instanceof RepairSession && !$message instanceof SelectHistoryEntry && !$message instanceof AttachRun) {
                $this->initializeForOwner($runId, $message);
            }

            // Resume owns completed-command reuse at the same locked receive
            // boundary as application. Stop duplicates before history-tail discard.
            if ($message instanceof ApplyCommand && $this->resumeCommands->isResumeCommand($message)
                && null !== $this->resumeCommands->find($runId, $message->idempotencyKey())) {
                $this->releaseTerminalChild($runId);

                return $envelope;
            }

            $handled = $stack->next()->handle($envelope, $stack);
            // Enqueue is not acceptance. Promote only after the owner committed
            // StartRun; deterministic launch redelivery can safely reach here again.
            if ($message instanceof StartRun && null !== $this->events->latestSequenceFor($runId)) {
                $child = $this->children->locate($runId);
                $status = $this->operationalStatus->findOperationalStatus($runId)?->status;
                if (null !== $child && RunStatus::Running === $status) {
                    try {
                        $entry = $this->artifacts->promoteToRunningForwardOnly($child->parentRunId, $child->artifactId, new \DateTimeImmutable());
                        if (null !== $entry) {
                            $this->children->register($entry);
                        }
                    } catch (\Throwable $exception) {
                        $this->logger->warning('child_run.artifact_running_persist_failed', ['run_id' => $runId, 'parent_run_id' => $child->parentRunId, 'artifact_id' => $child->artifactId, 'component' => 'run_control', 'event_type' => 'child_run.artifact_running_persist_failed', 'exception_class' => $exception::class]);
                    }
                }
            }

            if ($message instanceof StartRun || $message instanceof CompleteSubmissionDTO) {
                $this->releaseTerminalChild($runId);
            }

            return $handled;
        });

        // Include admission/recovery and the lock's after-release publication,
        // which both sit outside the narrower orchestrator/commit spans.
        return null === $this->tracer ? $consume() : $this->tracer->inSpan('run_control.consume', [
            'run_id' => $runId, 'message_type' => $message::class, 'component' => 'run_control',
        ], $consume, root: true);
    }

    /** Explicit owner entry, including maintenance after its integrity-only refusal checks. */
    public function initializeForOwner(string $runId, object $message): void
    {
        $this->locks->synchronized($runId, function () use ($runId, $message): void {
            $this->transitionRecovery->recover($runId);
            try {
                $this->registry->requireLoaded($runId);
            } catch (RunContextNotLoadedException) {
                $this->logger->info('owner.run.initializing', ['run_id' => $runId, 'component' => 'run_control', 'event_type' => 'owner.run.initializing']);
                // This is the audited owner-entry boundary. Unknown identities never
                // become queued runs; worker replacement uses the actual envelope ID.
                if (!$this->sessions->exists($runId) && null === $this->children->locate($runId)) {
                    if ($message instanceof RepairSession || $message instanceof SelectHistoryEntry) {
                        // Maintenance retains its narrow no-events/refusal response,
                        // without admitting unknown identities into the registry.
                        return;
                    }
                    throw new \RuntimeException('Owner initialization refused unregistered run: '.$runId);
                }
                if (null === $this->events->latestSequenceFor($runId)) {
                    if ($message instanceof RepairSession || $message instanceof SelectHistoryEntry) {
                        return;
                    }
                    if ($message instanceof DeliverBackgroundCompletionDTO && isset($message->origin['message_attribution']) && $this->sessions->exists($runId)) {
                        // The real session's worker can receive an attributed notification before StartRun.
                        // Let Messenger durably redeliver after initialization; notification delivery
                        // must not create a run or put an event before its canonical start.
                        throw new RecoverableMessageHandlingException('Attributed notification is waiting for session history: '.$runId, retryDelay: 1000);
                    }
                    // Reservation alone does not authorize ordinary commands to
                    // recreate lost history. Start and shell entry, or cancellation
                    // of a reserved child before StartRun, are explicit new-run paths.
                    if (!$message instanceof StartRun && !$message instanceof ApplyShellCommand
                        && !($message instanceof ApplyCommand && 'cancel' === $message->kind && null !== $this->children->locate($runId))
                    ) {
                        throw new \RuntimeException('Owner recovery requires canonical history: '.$runId);
                    }
                    $this->registry->createNew($runId);
                } else {
                    $recovered = $this->replay->rebuildIfStale(RunState::queued($runId), $runId)->rebuiltState;
                    if (null === $recovered || $recovered->runId !== $runId || 0 >= $recovered->lastSeq) {
                        throw new \RuntimeException('Owner recovery produced no state: '.$runId);
                    }
                    $child = $this->children->locate($runId);
                    if (null !== $child) {
                        if (null !== $recovered->parentRunId && $recovered->parentRunId !== $child->parentRunId) {
                            throw new \RuntimeException('Owner recovery parent identity conflicts with child reservation: '.$runId);
                        }
                        // Pre-start cancellation has no run_started metadata to restore ownership.
                        $recovered = $recovered->with(['parentRunId' => $child->parentRunId]);
                    }
                    $this->registry->loadRecovered($recovered);
                }
            }
        });
    }

    /** Late no-op handlers bypass RunMessageProcessor's terminal child release. */
    private function releaseTerminalChild(string $runId): void
    {
        $child = $this->children->locate($runId);
        $status = $this->operationalStatus->findOperationalStatus($runId)?->status;
        if (null !== $child && null !== $status && $status->isTerminal()) {
            $this->registry->release($runId);
        }
    }
}
