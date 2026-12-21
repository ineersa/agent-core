<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\CoordinationActionValidator;
use Ineersa\AgentCore\Application\Handler\HookDispatcher;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\CanonicalSequenceBoundActionInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitHookContext;
use Ineersa\AgentCore\Domain\Run\RunState;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

final readonly class RunCommit
{
    public function __construct(
        private ActiveRunContextInterface $activeRunContext,
        private PreparedTransitionEventStoreInterface $eventStore,
        private LoggerInterface $logger,
        private TransitionFinalizer $finalizer,
        private HookDispatcher $hookDispatcher,
        private RunTracer $tracer,
        private CoordinationActionValidator $actionValidator,
    ) {
    }

    /**
     * Stage immutable bytes before the application transaction. The owner lock
     * covers the decision and publication; only live effects leave after release.
     *
     * @param list<RunEvent> $events
     * @param list<object>   $effects
     * @param list<object>   $postCommitEffects
     * @param list<object>   $postCommitActions
     */
    public function commit(RunState $state, RunState $nextState, array $events, array $effects = [], bool $dispatchAfterTurnHooks = true, array $postCommitEffects = [], array $postCommitActions = []): RunState
    {
        $attributes = ['run_id' => $nextState->runId, 'turn_no' => $nextState->turnNo, 'step_id' => $nextState->activeStepId];
        $this->assertTransitionReady($state->runId);
        $afterTurnActions = [];
        if ($dispatchAfterTurnHooks || \in_array(RunEventTypeEnum::HistoryTailDiscarded->value, array_column($events, 'type'), true)) {
            $afterTurnActions = $this->probe('commit.prepare_hooks', $attributes, fn () => $this->hookDispatcher->prepareAfterTurnCommit(
                AfterTurnCommitHookContext::fromRunState($nextState, $events, \count($effects)), $state->lastSeq,
            ));
        }
        foreach ([...$postCommitActions, ...$afterTurnActions] as $action) {
            $this->actionValidator->validate($action);
        }
        $persist = function () use ($state, $nextState, $events, $effects, $afterTurnActions, $dispatchAfterTurnHooks, $postCommitEffects, $postCommitActions, $attributes): RunState {
            /** @var list<RunEvent> $persistedEvents */
            $persistedEvents = [];
            if ([] !== $events) {
                $persistedEvents = $this->probe('commit.append', $attributes, fn () => $this->eventStore->appendTransition($events, $state->lastSeq));
                $verifiedSource = $this->probe('commit.verify_pending', $attributes, fn () => $this->eventStore->verifiedPendingTransition($nextState->runId))
                    ?? throw new \RuntimeException('Staged transition disappeared before commit.');
                if ($verifiedSource->runId !== $nextState->runId || $verifiedSource->eventSequences !== array_column($persistedEvents, 'seq')) {
                    throw new \RuntimeException('Prepared transition differs from the staged event batch.');
                }
            } else {
                // Readiness above fences any unpublished append. A SQL-only
                // commitment advances the same owner revision without staging.
                $verifiedSource = new VerifiedTransitionDTO(Uuid::v7()->toRfc4122(), $nextState->runId, [], $state->lastSeq);
            }
            $actions = [...$postCommitActions, ...$afterTurnActions];
            foreach ($actions as $index => $action) {
                if ($action instanceof CanonicalSequenceBoundActionInterface) {
                    $actions[$index] = $action->bindCanonicalSequences($verifiedSource->eventSequences);
                }
            }

            $committedState = $nextState;
            if ([] !== $persistedEvents) {
                $lastPersisted = $persistedEvents[array_key_last($persistedEvents)];
                $committedState = $nextState->with([
                    'version' => $nextState->version + 1,
                    'lastSeq' => $lastPersisted->seq,
                ]);
            }

            try {
                $this->probe('commit.finalizer', $attributes, fn () => $this->finalizer->complete(
                    $committedState->runId,
                    $verifiedSource,
                    [...$effects, ...$postCommitEffects],
                    $actions,
                    fn () => $this->probe('commit.publish_context', $attributes, fn () => $this->activeRunContext->replaceCurrent($committedState)),
                ));
            } catch (\Throwable $exception) {
                // A rollback or failed publication must not leave speculative owner state.
                $this->activeRunContext->release($committedState->runId);
                throw $exception;
            }
            $this->logCommittedEvents($committedState, $persistedEvents);

            // A finished child leaves owner memory after its terminal transition is
            // verified and finalized. Canonical history and the narrow projection
            // are enough for later parent delivery; keep the returned RunState for
            // this caller's in-flight observers without retaining registry residency.
            if (null !== $committedState->parentRunId && $committedState->status->isTerminal()) {
                $this->activeRunContext->release($committedState->runId);
            }

            if (!$dispatchAfterTurnHooks) {
                return $committedState;
            }

            try {
                $this->probe('commit.after_turn_observers', $attributes, fn () => $this->hookDispatcher->dispatchAfterTurnCommit(
                    AfterTurnCommitHookContext::fromRunState($committedState, $persistedEvents, \count($effects)),
                ));
            } catch (\Throwable $exception) {
                $this->logger->warning('After-turn commit hook failed (best-effort)', [
                    'run_id' => $committedState->runId,
                    'turn_no' => $committedState->turnNo,
                    'step_id' => $committedState->activeStepId,
                    'exception' => $exception,
                ]);
            }

            return $committedState;
        };

        return $this->tracer->inSpan('persistence.commit', [
            'run_id' => $nextState->runId,
            'turn_no' => $nextState->turnNo,
            'step_id' => $nextState->activeStepId,
            'event_count' => \count($events),
            'effects_count' => \count($effects),
        ], $persist);
    }

    public function assertTransitionReady(string $runId): void
    {
        $this->probe('commit.readiness', ['run_id' => $runId], fn () => $this->eventStore->assertTransitionReady($runId));
    }

    /**
     * @template T
     *
     * @param array<string, mixed> $attributes
     * @param callable(): T        $operation
     *
     * @return T
     */
    private function probe(string $phase, array $attributes, callable $operation): mixed
    {
        return $this->tracer->inSpan('latency_probe.'.$phase, ['latency_probe' => true, ...$attributes], $operation);
    }

    /** @param list<RunEvent> $events */
    private function logCommittedEvents(RunState $state, array $events): void
    {
        if ([] === $events) {
            return;
        }

        $eventsByType = [];
        foreach ($events as $event) {
            $eventsByType[$event->type] = ($eventsByType[$event->type] ?? 0) + 1;
        }

        $this->logger->info('persistence.events_committed', [
            'run_id' => $state->runId,
            'turn_no' => $state->turnNo,
            'event_count' => \count($events),
            'events_by_type' => $eventsByType,
            'new_status' => $state->status->value,
            'component' => 'storage',
        ]);
    }
}
