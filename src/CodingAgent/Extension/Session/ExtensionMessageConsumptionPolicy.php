<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Extension\Session;

use Ineersa\AgentCore\Contract\CommandConsumptionPolicyInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Command\DTO\CommandConsumptionDecisionDTO;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;

final class ExtensionMessageConsumptionPolicy implements CommandConsumptionPolicyInterface
{
    public function prepare(RunState $state, PendingCommand $command): ?CommandConsumptionDecisionDTO
    {
        // An extension follow-up can predate the question. Only deliberate
        // user input may supersede it at the mailbox boundary.
        if (CoreCommandKind::FollowUp === $command->kind
            && \is_array($command->payload['message']['metadata']['extension_message'] ?? null)
            && (RunStatus::WaitingHuman === $state->status || [] !== $state->pendingHumanInputRequests)) {
            return new CommandConsumptionDecisionDTO(defer: true);
        }

        return null;
    }
}
