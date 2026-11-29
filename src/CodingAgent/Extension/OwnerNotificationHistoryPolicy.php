<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension;

use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\History\HistoryTailDiscardInterface;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AbstractAgentBusMessage;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\CodingAgent\Application\BackgroundCompletion\DTO\BackgroundCompletionProvenanceDTO;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

#[AsDecorator(decorates: HistoryTailDiscardInterface::class)]
final readonly class OwnerNotificationHistoryPolicy implements HistoryTailDiscardInterface
{
    public function __construct(#[AutowireDecorated] private HistoryTailDiscardInterface $inner, private CommandStoreInterface $commands)
    {
    }

    public function isContextMutatingMessage(AbstractAgentBusMessage $message): bool
    {
        if ($message instanceof AdvanceRun) {
            $pending = $this->commands->pending($message->runId());
            if ([] !== $pending && array_all($pending, static fn (PendingCommand $command): bool => OwnerNotificationDelivery::owns($command)
                || ($command->payload['provenance'] ?? null) instanceof BackgroundCompletionProvenanceDTO)) {
                return false;
            }
        }

        return $this->inner->isContextMutatingMessage($message);
    }

    public function prepareForwardTailDiscard(string $runId, RunState $state): ?RunEvent
    {
        return $this->inner->prepareForwardTailDiscard($runId, $state);
    }

    public function afterDiscardCommitted(string $runId): void
    {
        $this->inner->afterDiscardCommitted($runId);
    }
}
