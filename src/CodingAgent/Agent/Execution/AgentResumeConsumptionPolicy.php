<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution;

use Ineersa\AgentCore\Contract\CommandConsumptionPolicyInterface;
use Ineersa\AgentCore\Domain\Command\DTO\CommandConsumptionDecisionDTO;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;

/**
 * A continuation can wait in the child's mailbox longer than its call waits for it. The child runs it only while that
 * call still does, so a later resume never starts together with a task the parent gave up.
 */
final readonly class AgentResumeConsumptionPolicy implements CommandConsumptionPolicyInterface
{
    public function __construct(private DeferredSubagentBatchRepository $batches, private AgentResumeCommandReader $resumeCommands)
    {
    }

    public function prepare(RunState $state, PendingCommand $command): ?CommandConsumptionDecisionDTO
    {
        if (!$this->resumeCommands->isResumeCommand($command)) {
            return null;
        }
        // A failed resume is never the latest invocation, so its command matches none.
        $latest = $this->batches->findLatestOfChild($state->runId);
        if (null !== $latest && null === $latest->interruptionKind && $command->idempotencyKey === AgentResumeCommandReader::commandKey($state->runId, $latest->lifecycleId)) {
            return null;
        }

        return new CommandConsumptionDecisionDTO('The agent_resume call of this task was interrupted, failed or replaced by a later one.');
    }
}
