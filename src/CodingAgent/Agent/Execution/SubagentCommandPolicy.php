<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution;

use Ineersa\AgentCore\Contract\CommandConsumptionPolicyInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Command\DTO\CommandConsumptionDecisionDTO;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;

/**
 * A command that a `subagent` or `agent_resume` call sends to its child names that call, and can reach the child late.
 * It counts only while the call is the child's current one: a continuation if the call was not interrupted, a cancel if
 * it was. So a later resume neither starts with a task the parent gave up nor ends by the cancel of an earlier call.
 *
 * A continuation is judged when it leaves the mailbox. A cancel never waits there, so it is judged when it is received.
 */
final readonly class SubagentCommandPolicy implements CommandConsumptionPolicyInterface
{
    /** Payload field of a cancel. Without it the cancel comes from the user or a tool and always counts. */
    public const string INVOCATION = 'invocation_id';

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

    /** @return string|null why the child must ignore this cancel */
    public function refuseCancel(ApplyCommand $command): ?string
    {
        $lifecycleId = CoreCommandKind::Cancel === $command->kind ? $command->payload[self::INVOCATION] ?? null : null;
        if (null === $lifecycleId) {
            return null;
        }
        $latest = $this->batches->findLatestOfChild($command->runId());

        return $lifecycleId === $latest?->lifecycleId && null !== $latest->interruptionKind ? null
            : 'The call that sent this cancel was not interrupted or was replaced by a later one.';
    }
}
