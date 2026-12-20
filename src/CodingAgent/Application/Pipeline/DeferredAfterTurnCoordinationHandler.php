<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\Pipeline;

use Ineersa\AgentCore\Contract\CoordinationActionValidatorInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption\InterruptDeferredSubagentBatchMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation\ObserveDeferredSubagentBatchChildTurnMessage;
use Ineersa\CodingAgent\Application\Message\DeferredAfterTurnCoordinationDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class DeferredAfterTurnCoordinationHandler implements CoordinationActionValidatorInterface
{
    public function __construct(private DeferredSubagentBatchRepository $batches, private MessageBusInterface $commandBus)
    {
    }

    #[AsMessageHandler(bus: 'agent.command.bus')]
    public function __invoke(DeferredAfterTurnCoordinationDTO $action, VerifiedTransitionDTO $pending): void
    {
        $this->validate($action);
        if ($pending->runId !== $action->runId || $pending->predecessorSequence !== $action->predecessorSequence) {
            throw new \RuntimeException('After-turn coordination requires its verified owner transition.');
        }
        if ($action->message instanceof InterruptDeferredSubagentBatchMessage) {
            // An ordinary parent cancellation must survive a lost wakeup. Preserve
            // first-wins and natural completion just as the interruption consumer does.
            $batch = $this->batches->findByLifecycleId($action->message->batchLifecycleId);
            if (null !== $batch && $batch->parentRunId === $action->runId && null === $batch->interruptionKind
                && null === $batch->completionSource && null === $batch->terminalCompletionEnqueuedAt
                && array_any($batch->children, static fn ($child): bool => !$child->childLifecycleProjection?->childStatus->isTerminal())) {
                $this->batches->persistInterruptionIntent($batch->lifecycleId, $action->message->kind, new \DateTimeImmutable(), $batch->projectionVersion);
            }

            return;
        }
        if (array_map(static fn ($event): int => $event->seq, $action->message->committedEvents) !== $pending->eventSequences) {
            throw new \RuntimeException('Child observation differs from the allocated canonical sequences.');
        }
        $this->commandBus->dispatch($action->message);
    }

    public function supports(object $action): bool
    {
        return $action instanceof DeferredAfterTurnCoordinationDTO || $action instanceof InterruptDeferredSubagentBatchMessage;
    }

    public function validate(object $action): void
    {
        if ($action instanceof InterruptDeferredSubagentBatchMessage && '' !== $action->batchLifecycleId) {
            return;
        }
        if (!$action instanceof DeferredAfterTurnCoordinationDTO || '' === $action->runId || $action->predecessorSequence < 0) {
            throw new \RuntimeException('Invalid after-turn coordination identity.');
        }
        if ($action->message instanceof ObserveDeferredSubagentBatchChildTurnMessage && ($action->message->childRunId !== $action->runId || [] === $action->message->committedEvents)) {
            throw new \RuntimeException('Invalid child observation owner.');
        }
    }
}
