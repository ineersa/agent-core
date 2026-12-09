<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\History\HistoryTailDiscardInterface;
use Ineersa\AgentCore\Domain\Message\AbstractAgentBusMessage;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Infrastructure\RunLogContext;

/**
 * The run_control owner serializes transitions under RunLockManager. A run's
 * full state lives in its process-local active context; canonical events are
 * replayed only when that context has been invalidated or is first needed.
 */
final readonly class RunMessageProcessor
{
    /** @var list<RunMessageHandler> */
    private array $handlers;

    /** @param iterable<RunMessageHandler> $handlers */
    public function __construct(
        private ActiveRunContextInterface $activeRunContext,
        private RunLockManager $runLockManager,
        private RunCommit $runCommit,
        iterable $handlers,
        private CommandStoreInterface $commands,
        private HistoryTailDiscardInterface $historyTailDiscard,
    ) {
        $this->handlers = [...$handlers];
    }

    /**
     * @param bool $dispatchAfterTurnHooks Whether the handler's transition runs the after-turn hooks, as a turn
     *                                     does. Attach and history selection turn them off for their context
     *                                     refreshes: maintenance is not a turn
     */
    public function process(string $scope, AbstractAgentBusMessage $message, bool $dispatchAfterTurnHooks = true): void
    {
        $runId = $message->runId();
        RunLogContext::enter([
            'run_id' => $runId,
            'scope' => $scope,
            'queue' => 'agent.command.bus',
            'message_type' => $message::class,
        ]);

        try {
            $this->runLockManager->synchronized($runId, function () use ($message, $runId, $dispatchAfterTurnHooks): void {
                $handler = $this->resolveHandler($message);
                RunLogContext::enter([
                    'handler' => $handler::class,
                    'component' => $handler instanceof RunMessageHandlerLogComponentInterface
                        ? $handler->getLogComponent()
                        : 'runtime',
                ]);
                try {
                    $this->runCommit->assertTransitionReady($runId);
                    // A duplicate pending command cannot discard selected history.
                    // Completed IDs are absent and may be submitted again.
                    if ($message instanceof ApplyCommand && $this->commands->has($runId, $message->idempotencyKey())) {
                        return;
                    }
                    $state = $this->activeRunContext->requireLoaded($runId);
                    // A context-mutating action may append history_tail_discarded
                    // before its normal handler transition. Persist this separate
                    // canonical mutation immediately, including no-op handlers.
                    if ($this->historyTailDiscard->isContextMutatingMessage($message)) {
                        $discardEvent = $this->historyTailDiscard->prepareForwardTailDiscard($runId, $state);
                        if (null !== $discardEvent) {
                            $this->runCommit->commit($state, $state, [$discardEvent], dispatchAfterTurnHooks: false);
                            $state = $this->activeRunContext->requireLoaded($runId);
                            $this->historyTailDiscard->afterDiscardCommitted($runId);
                        }
                    }

                    $result = $handler->handle($message, $state);
                    if (null === $result->nextState) {
                        if ([] !== $result->postCommitEffects || [] !== $result->postCommitActions) {
                            $this->runCommit->commit($state, $state, [], dispatchAfterTurnHooks: false, postCommitEffects: $result->postCommitEffects, postCommitActions: $result->postCommitActions);
                        } elseif (null !== $state->parentRunId && $state->status->isTerminal()) {
                            // Owner recovery can rehydrate a finished child for a late
                            // no-op envelope. The durable outcome already exists, so do
                            // not keep that recovered execution graph resident.
                            $this->activeRunContext->release($runId);
                        }

                        return;
                    }

                    $this->runCommit->commit($state, $result->nextState, $result->events, $result->effects, dispatchAfterTurnHooks: $dispatchAfterTurnHooks, postCommitEffects: $result->postCommitEffects, postCommitActions: $result->postCommitActions);
                } finally {
                    RunLogContext::leave();
                }
            });
        } finally {
            RunLogContext::leave();
        }
    }

    private function resolveHandler(object $message): RunMessageHandler
    {
        foreach ($this->handlers as $handler) {
            if ($handler->supports($message)) {
                return $handler;
            }
        }
        throw new \LogicException(\sprintf('No run message handler supports message of type "%s".', $message::class));
    }
}
