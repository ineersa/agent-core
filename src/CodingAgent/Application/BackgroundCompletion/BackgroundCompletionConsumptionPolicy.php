<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\BackgroundCompletion;

use Ineersa\AgentCore\Contract\CommandConsumptionPolicyInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Domain\Command\DTO\CommandConsumptionDecisionDTO;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Application\BackgroundCompletion\DTO\BackgroundCompletionProvenanceDTO;
use Ineersa\CodingAgent\Entity\BackgroundCompletionReceiptRepository;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class BackgroundCompletionConsumptionPolicy implements CommandConsumptionPolicyInterface
{
    public function __construct(private BackgroundCompletionReceiptRepository $receipts, private ValidatorInterface $validator, private DeferredToolCompletionRepositoryInterface $deferred, private SessionRunEventStore $events)
    {
    }

    public function interrupted(?string $id): bool
    {
        return null !== $id && true === $this->deferred->findMetadataByDeferredId($id)?->interruptionReason?->preventsContinuation();
    }

    public function parked(?string $id): bool
    {
        return null !== $id && true === $this->deferred->findMetadataByDeferredId($id)?->continuationRequired;
    }

    /** @param array<string, mixed> $origin */
    public function notificationInterruption(array $origin, RunState $state): bool
    {
        return true === ($origin['interrupted'] ?? false)
            || (true === ($origin['retire_on_owner_cancel'] ?? false) && \in_array($state->status, [RunStatus::Cancelling, RunStatus::Cancelled], true))
            || (isset($origin['message_attribution']) && RunStatus::Failed === $state->status);
    }

    public function mustDefer(RunState $state, ?string $deferredId): bool
    {
        // Passive completions do not abandon a human question or launch a
        // divergent turn from a selected history prefix.
        return RunStatus::WaitingHuman === $state->status || [] !== $state->pendingHumanInputRequests
            || $this->parked($deferredId) || $this->events->hasForwardTail($state->runId, $state->turnNo);
    }

    public function prepare(RunState $state, PendingCommand $command): ?CommandConsumptionDecisionDTO
    {
        $provenance = $command->payload['provenance'] ?? null;
        if (!$provenance instanceof BackgroundCompletionProvenanceDTO) {
            return null;
        }
        $errors = $this->validator->validate($provenance);
        if (\count($errors) > 0) {
            throw new ValidationFailedException($provenance, $errors);
        }
        $receipt = $this->receipts->receipt($provenance->identity)
            ?? throw new \RuntimeException('Background completion mailbox entry has no admission receipt.');
        if ($receipt->sourceRunId !== $provenance->sourceRunId || $command->idempotencyKey !== $receipt->identity) {
            throw new \RuntimeException('Background completion mailbox provenance differs from its receipt.');
        }
        if ($receipt->destinationRunId !== $state->runId || BackgroundCompletionDispositionEnum::Pending !== $receipt->disposition) {
            return new CommandConsumptionDecisionDTO('Background completion already consumed or transferred.');
        }
        $interrupted = $this->interrupted($receipt->deferredId) || $this->notificationInterruption($receipt->origin, $state);
        if (!$interrupted && $this->mustDefer($state, $receipt->deferredId)) {
            return new CommandConsumptionDecisionDTO(defer: true);
        }
        $forward = !$interrupted && null !== $state->parentRunId && ($state->status->isTerminal() || RunStatus::Cancelling === $state->status);

        return new CommandConsumptionDecisionDTO(
            $interrupted ? 'Interrupted invocation completion retired.' : ($forward ? 'Background completion transferred to its root owner without resuming this child.' : null),
            ['background_completion' => [
                'identity' => $receipt->identity,
                'source_run_id' => $receipt->sourceRunId,
                'destination_run_id' => $state->runId,
                'disposition' => $forward ? BackgroundCompletionDispositionEnum::Forwarding->value : BackgroundCompletionDispositionEnum::Consumed->value,
            ]],
        );
    }
}
