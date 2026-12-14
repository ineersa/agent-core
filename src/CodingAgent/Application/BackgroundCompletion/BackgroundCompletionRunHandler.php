<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\BackgroundCompletion;

use Ineersa\AgentCore\Application\Handler\CommandMailboxCoordinationFactory;
use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\RunMessageHandler;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Coordination\DTO\DispatchLocalMetadataMessageDTO;
use Ineersa\AgentCore\Domain\Coordination\EnqueueCommandDTO;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactEntryDTO;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunDirectory;
use Ineersa\CodingAgent\Application\BackgroundCompletion\DTO\BackgroundCompletionProvenanceDTO;
use Ineersa\CodingAgent\Application\BackgroundCompletion\DTO\BackgroundCompletionReceiptDTO;
use Ineersa\CodingAgent\Application\BackgroundCompletion\DTO\RecordBackgroundCompletionDTO;
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Entity\BackgroundCompletionReceiptRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Native policy runs only after RunMessageProcessor recovers pending work. */
final readonly class BackgroundCompletionRunHandler implements RunMessageHandler
{
    public function __construct(
        private BackgroundCompletionReceiptRepository $receipts,
        private AgentChildRunDirectory $children,
        private AgentArtifactRegistry $artifacts,
        private ApplyCommandHandler $commands,
        private NormalizerInterface $normalizer,
        private ValidatorInterface $validator,
        private CommandStoreInterface $mailbox,
        private BackgroundCompletionConsumptionPolicy $consumption,
        private EventFactory $events,
        private LoggerInterface $logger,
    ) {
    }

    public function supports(object $message): bool
    {
        return $message instanceof DeliverBackgroundCompletionDTO;
    }

    public function handle(object $message, RunState $state): HandlerResult
    {
        if (!$message instanceof DeliverBackgroundCompletionDTO) {
            throw new \InvalidArgumentException('Unsupported background completion message.');
        }
        $errors = $this->validator->validate($message);
        if (\count($errors) > 0) {
            throw new ValidationFailedException($message, $errors);
        }
        $receipt = $this->receipts->receipt($message->identity);
        if (null !== $receipt) {
            if (BackgroundCompletionDispositionEnum::Pending === $receipt->disposition
                && $receipt->destinationRunId === $state->runId
                && ($this->consumption->interrupted($receipt->deferredId) || $this->consumption->notificationInterruption($receipt->origin, $state) || (null !== $state->parentRunId && $state->status->isTerminal()))) {
                return $this->retireTerminalPending($receipt, $state);
            }
            // A consumed child admission remains consumed even if the original
            // producer retries after cancellation or an explicit agent_resume.
            if (BackgroundCompletionDispositionEnum::Forwarding !== $receipt->disposition) {
                return new HandlerResult();
            }
            if ($state->runId !== $receipt->destinationRunId) {
                return new HandlerResult(postCommitEffects: [$this->forward($receipt)]);
            }
            $receipt = new BackgroundCompletionReceiptDTO(
                $receipt->identity, $receipt->sourceRunId, $receipt->acceptedDestinationRunId,
                $receipt->destinationRunId, $receipt->rootRunId, $receipt->text,
                $receipt->forwardedText, BackgroundCompletionDispositionEnum::Pending,
                $receipt->deferredId, $receipt->invocation,
                $receipt->origin,
            );
        } else {
            if (null !== $message->sourceRunId && $message->sourceRunId !== $state->runId) {
                throw new \RuntimeException('Forwarded background completion has no durable source receipt.');
            }
            $owner = null === $state->parentRunId ? null : $this->children->locate($state->runId);
            if (null !== $state->parentRunId && null === $owner) {
                throw new \RuntimeException('Background completion child owner identity is missing.');
            }
            // Native children have one immediate top-level owner. Attribution is
            // frozen with the source, never rebuilt from a later resumed attempt.
            $rootRunId = $owner->parentRunId ?? $state->runId;
            $ownerAgentId = null === $owner ? null : $this->ownerAgentId($owner, $state->runId);
            $forwardedText = null === $owner ? $message->text : \sprintf(
                "Background completion from child owner %s%s. The child was not resumed.\n\n%s",
                $owner->agentName,
                null === $ownerAgentId ? '' : ' agent_id: '.$ownerAgentId,
                $message->text,
            );
            $interrupted = $this->consumption->interrupted($message->deferredId) || $this->consumption->notificationInterruption($message->origin, $state);
            $forward = !$interrupted && null !== $state->parentRunId && ($state->status->isTerminal() || RunStatus::Cancelling === $state->status);
            $destination = $forward ? $rootRunId : $state->runId;
            $receipt = new BackgroundCompletionReceiptDTO(
                $message->identity, $state->runId, $destination, $destination,
                $rootRunId, $message->text, $forwardedText,
                $interrupted ? BackgroundCompletionDispositionEnum::Consumed : ($forward ? BackgroundCompletionDispositionEnum::Forwarding : BackgroundCompletionDispositionEnum::Pending),
                $message->deferredId,
                $message->invocation,
                $message->origin,
            );
            if ($interrupted) {
                return new HandlerResult(postCommitActions: [new DispatchLocalMetadataMessageDTO(new RecordBackgroundCompletionDTO($receipt))]);
            }
            if ($forward) {
                // The durable obligation precedes the best-effort send. Native
                // completion polling retries it until root mailbox admission.
                return new HandlerResult(
                    postCommitEffects: [$this->forward($receipt)],
                    postCommitActions: [new DispatchLocalMetadataMessageDTO(new RecordBackgroundCompletionDTO($receipt))],
                );
            }
        }

        $text = $state->runId === $receipt->sourceRunId ? $receipt->text : $receipt->forwardedText;
        if (null !== $receipt->deferredId) {
            $text = \sprintf("Background code_mode result (run_id: %s, tool_call_id: %s, invocation: %s).\n\n%s", $receipt->sourceRunId, $receipt->invocation?->toolCallId, $receipt->deferredId, $text);
        }
        // The first retained admission owns attribution. Forwarding changes the
        // recipient, not the producer, and retries cannot replace this mapping.
        $metadata = ['background_completion' => [
            'kind' => null === $receipt->deferredId ? 'completion' : 'code_mode',
            ...$receipt->origin,
            'identity' => $receipt->identity,
            'run_id' => $receipt->sourceRunId,
            'tool_call_id' => $receipt->origin['tool_call_id'] ?? $receipt->invocation?->toolCallId,
            'invocation_id' => $receipt->deferredId,
        ]];
        $payload = $this->normalizer->normalize(new AgentMessage('user', [['type' => 'text', 'text' => $text]], metadata: $metadata), context: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);
        $result = $this->commands->handle(new ApplyCommand(
            $state->runId, $state->turnNo, $receipt->identity, 1, $receipt->identity,
            CoreCommandKind::AppendMessage, [
                'message' => $payload,
                'provenance' => new BackgroundCompletionProvenanceDTO(
                    $receipt->identity,
                    $receipt->sourceRunId,
                    $receipt->deferredId,
                ),
            ],
        ), $state);
        if (!array_any($result->postCommitActions, static fn (object $action): bool => $action instanceof EnqueueCommandDTO)) {
            // Mailbox refusal must not acknowledge admission. A forwarding
            // obligation remains outstanding for the next native poll.
            return $result;
        }

        $events = array_map(static fn (RunEvent $event): RunEvent => new RunEvent(
            $event->runId, $event->seq, $event->turnNo, $event->type,
            [...$event->payload, 'background_completion' => [
                'identity' => $receipt->identity,
                'source_run_id' => $receipt->sourceRunId,
                'deferred_id' => $receipt->deferredId,
                'accepted_destination_run_id' => $receipt->acceptedDestinationRunId,
                'destination_run_id' => $receipt->destinationRunId,
            ]], $event->createdAt,
        ), $result->events);

        return new HandlerResult($result->nextState, $events, $result->effects, $result->postCommitEffects, [
            new DispatchLocalMetadataMessageDTO(new RecordBackgroundCompletionDTO($receipt)),
            ...$result->postCommitActions,
        ]);
    }

    private function retireTerminalPending(BackgroundCompletionReceiptDTO $receipt, RunState $state): HandlerResult
    {
        foreach ($this->mailbox->pending($state->runId) as $command) {
            if ($command->idempotencyKey !== $receipt->identity) {
                continue;
            }
            $decision = $this->consumption->prepare($state, $command);
            if (null === $decision || null === $decision->retirementReason) {
                throw new \RuntimeException('Terminal background receipt lacks its native mailbox retirement decision.');
            }
            // Permanent worker failure can retain an old currentOperation, so
            // AdvanceRun may not drain this row. Reuse the same consumption
            // policy and captured mailbox finalization without advancing the run
            // or touching unrelated pending user commands.
            $event = $this->events->event(
                $state->runId, $state->lastSeq + 1, $state->turnNo,
                RunEventTypeEnum::AgentCommandRejected->value,
                [
                    'kind' => $command->kind,
                    'idempotency_key' => $command->idempotencyKey,
                    'reason' => $decision->retirementReason,
                    'consumption_metadata' => $decision->metadata,
                ],
            );

            return CommandMailboxCoordinationFactory::finalize(new HandlerResult(
                $state->with(['version' => $state->version + 1, 'lastSeq' => $state->lastSeq + 1]), [$event],
            ));
        }
        throw new \RuntimeException('Pending background receipt has no pending mailbox entry.');
    }

    private function forward(BackgroundCompletionReceiptDTO $receipt): DeliverBackgroundCompletionDTO
    {
        return new DeliverBackgroundCompletionDTO(
            $receipt->destinationRunId,
            $receipt->identity,
            $receipt->forwardedText,
            $receipt->sourceRunId,
            $receipt->deferredId,
            $receipt->invocation,
            $receipt->origin,
        );
    }

    private function ownerAgentId(AgentArtifactEntryDTO $owner, string $runId): ?string
    {
        // Intentional local degradation: the agent_id only labels a completion
        // from an already located owner, so it is forwarded without it.
        $context = [
            'run_id' => $runId,
            'parent_run_id' => $owner->parentRunId,
            'component' => 'background_completion',
            'event_type' => 'background_completion.owner_agent_id_unavailable',
        ];
        try {
            $agentId = $this->artifacts->agentIdOf($owner->parentRunId, $owner->artifactId);
        } catch (\RuntimeException $exception) {
            $this->logger->warning('background_completion.owner_agent_id_unavailable', $context + ['exception_class' => $exception::class, 'error' => $exception->getMessage()]);

            return null;
        }
        if (null === $agentId) {
            $this->logger->warning('background_completion.owner_agent_id_unavailable', $context + ['error' => 'Child owner has no agent artifact reservation.']);
        }

        return $agentId;
    }
}
