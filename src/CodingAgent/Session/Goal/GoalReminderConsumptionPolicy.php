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
        if (CoreCommandKind::FollowUp !== $command->kind) {
            return null;
        }
        $revision = $command->payload['message']['metadata']['goal_revision'] ?? null;
        if (null === $revision) {
            return null;
        }
        $goal = $this->sessions->goalState($state->runId);
        if (null === $goal || null !== $goal['paused_at'] || $revision !== $goal['revision']) {
            return new CommandConsumptionDecisionDTO('Goal reminder is no longer current.');
        }
        if ([] !== $state->pendingHumanInputRequests || $this->events->hasForwardTail($state->runId, $state->turnNo)) {
            return new CommandConsumptionDecisionDTO(defer: true);
        }

        return null;
    }
}
