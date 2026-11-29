<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\AgentCore\Application\Pipeline\ApplyCommandHandler;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\RunMessageHandler;
use Ineersa\AgentCore\Contract\CommandConsumptionPolicyInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Command\DTO\CommandConsumptionDecisionDTO;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Coordination\DispatchCoordinationMessageDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Extension\DTO\DeliverOwnerNotificationDTO;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\SessionRunEventStore;

final readonly class OwnerNotificationDelivery implements RunMessageHandler, CommandConsumptionPolicyInterface
{
    public function __construct(private ApplyCommandHandler $commands, private SessionRunEventStore $events, private RunHistorySourceProviderInterface $sources)
    {
    }

    public function supports(object $message): bool
    {
        return $message instanceof DeliverOwnerNotificationDTO;
    }

    public function handle(object $message, RunState $state): HandlerResult
    {
        if (!$message instanceof DeliverOwnerNotificationDTO) {
            throw new \InvalidArgumentException('Expected an attributed owner notification.');
        }
        $notification = $message->notification;
        $attribution = $notification->attribution;
        if (null === $attribution || $notification->interrupted || $this->terminal($state)) {
            return new HandlerResult();
        }
        $key = $message->idempotencyKey();
        $source = $this->sources->historySource($state->runId);
        if ($source->log->hasSubmissionDecision($source->path, $state->runId, $key)) {
            return new HandlerResult();
        }
        $provenance = [
            'identity' => $key, 'tool_name' => 'extension_notification',
            'source' => $attribution->source, 'sender' => $attribution->sender,
            'message_id' => $attribution->messageId, 'reply_to' => $attribution->replyTo, 'notice' => $attribution->notice,
        ];
        $result = $this->commands->handle(new ApplyCommand($state->runId, $state->turnNo, $key, 1, $key, CoreCommandKind::AppendMessage, [
            'message' => (new AgentMessage('agent_communication', [['type' => 'text', 'text' => $notification->text]], metadata: ['agent_communication' => $provenance]))->toArray(),
            'extension_notification' => true,
        ]), $state);
        // Reuse native mailbox admission and its prepared actions. Freeze the
        // delivery identity in the existing submission index for redelivery.
        $events = array_map(static fn (RunEvent $event): RunEvent => new RunEvent(
            $event->runId, $event->seq, $event->turnNo, $event->type,
            [...$event->payload, 'agent_communication' => $provenance], $event->createdAt,
        ), $result->events);
        $actions = $this->mustDefer($state) ? array_values(array_filter($result->postCommitActions, static fn (object $action): bool => !$action instanceof DispatchCoordinationMessageDTO)) : $result->postCommitActions;

        return new HandlerResult($result->nextState, $events, $result->effects, $result->postCommitEffects, $actions);
    }

    public static function owns(PendingCommand $command): bool
    {
        return true === ($command->payload['extension_notification'] ?? false);
    }

    public function prepare(RunState $state, PendingCommand $command): ?CommandConsumptionDecisionDTO
    {
        return self::owns($command) ? new CommandConsumptionDecisionDTO(
            $this->terminal($state) ? 'Attributed notification retired because the owner failed or was cancelled.' : null,
            defer: $this->mustDefer($state),
        ) : null;
    }

    private function terminal(RunState $state): bool
    {
        return \in_array($state->status, [RunStatus::Cancelling, RunStatus::Cancelled, RunStatus::Failed], true);
    }

    private function mustDefer(RunState $state): bool
    {
        return \in_array($state->status, [RunStatus::WaitingHuman, RunStatus::Compacting], true)
            || [] !== $state->pendingHumanInputRequests
            || $this->events->hasForwardTail($state->runId, $state->turnNo);
    }
}
