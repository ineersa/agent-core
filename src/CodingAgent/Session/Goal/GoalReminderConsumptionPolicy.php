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
        $resume = $command->payload['message']['metadata']['goal_resume'] ?? null;
        $automatic = self::isAutomatic($command->kind, $command->payload);
        if (!$automatic && (CoreCommandKind::FollowUp !== $command->kind || !\is_string($resume))) {
            return null;
        }
        $goal = $this->sessions->goalState($state->runId);
        if (null === $goal || ($automatic ? $goal['paused'] : (!$goal['paused'] || $resume !== $goal['objective']))) {
            return new CommandConsumptionDecisionDTO('Goal continuation is no longer applicable.');
        }
        if ([] !== $state->pendingHumanInputRequests || ($automatic && $this->events->hasForwardTail($state->runId, $state->turnNo))) {
            return new CommandConsumptionDecisionDTO(defer: true);
        }

        return $automatic ? null : new CommandConsumptionDecisionDTO(metadata: ['goal_resume' => $resume]);
    }

    /** @param array<string, mixed> $payload */
    public static function isAutomatic(string $kind, array $payload): bool
    {
        return CoreCommandKind::FollowUp === $kind && true === ($payload['message']['metadata']['system_reminder'] ?? null);
    }
}
