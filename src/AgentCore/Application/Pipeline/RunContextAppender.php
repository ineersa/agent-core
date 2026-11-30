<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Pipeline;

use Ineersa\AgentCore\Contract\RunContextContributorInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Run\RunState;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** Applies generated append messages inside the owner's existing transition/commit. */
final readonly class RunContextAppender
{
    /** @param iterable<RunContextContributorInterface> $contributors */
    public function __construct(
        #[AutowireIterator('agent_core.run_context_contributor')]
        private iterable $contributors = [],
    ) {
    }

    public function append(RunState $state): CommandApplicationResult
    {
        $messages = $state->messages;
        $events = [];
        foreach ($this->contributors as $contributor) {
            $message = $contributor->contextMessage($state);
            if (null === $message) {
                continue;
            }
            if ('user-context' !== $message->role) {
                throw new \LogicException('Run context contributors must return user-context messages.');
            }
            $messages[] = $message;
            // Use the existing append-message replay contract, not a second history writer.
            // AdvanceRun's idempotency covers the whole append. No mailbox command
            // was consumed, so there is no command key or receipt to finalize.
            $events[] = [
                'type' => RunEventTypeEnum::AgentCommandApplied->value,
                'payload' => [
                    'kind' => CoreCommandKind::AppendMessage,
                    'message' => $message->toArray(),
                ],
            ];
        }

        return new CommandApplicationResult($state->with(['messages' => $messages]), $events, false);
    }
}
