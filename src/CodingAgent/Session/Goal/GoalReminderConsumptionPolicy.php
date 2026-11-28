<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\Goal;

use Ineersa\AgentCore\Contract\CommandConsumptionPolicyInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Command\DTO\CommandConsumptionDecisionDTO;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Session\SessionRunEventStore;

final readonly class GoalReminderConsumptionPolicy implements CommandConsumptionPolicyInterface
{
    public function __construct(private HatfieldSessionRepository $sessions, private SessionRunEventStore $events)
    {
    }

    public function prepare(RunState $state, PendingCommand $command): ?CommandConsumptionDecisionDTO
    {
        if (!self::isAutomatic($command->kind, $command->payload)) {
            return null;
        }
        $goal = $this->sessions->goalState($state->runId);
        if (null === $goal || $goal['paused']) {
            return new CommandConsumptionDecisionDTO('Goal continuation is no longer applicable.');
        }
        if ([] !== $state->pendingHumanInputRequests || $this->events->hasForwardTail($state->runId, $state->turnNo)) {
            return new CommandConsumptionDecisionDTO(defer: true);
        }

        return null;
    }

    /** @param array<string, mixed> $payload */
    public static function isAutomatic(string $kind, array $payload): bool
    {
        return CoreCommandKind::FollowUp === $kind && true === ($payload['message']['metadata']['system_reminder'] ?? null);
    }
}
