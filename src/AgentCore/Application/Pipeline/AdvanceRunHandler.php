<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\AdvanceRunCoordinationFactory;
use Ineersa\AgentCore\Application\Handler\CommandMailboxCoordinationFactory;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Replay\LlmInputDigestCodec;
use Ineersa\AgentCore\Contract\Compaction\CompactionTriggerEnum;
use Ineersa\AgentCore\Contract\Compaction\PreLlmCompactionGuardInterface;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\CompactRun;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;
use Ineersa\AgentCore\Domain\Run\DTO\CurrentOperationDTO;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;

final readonly class AdvanceRunHandler implements RunMessageHandler
{
    public function __construct(
        private CommandMailboxPolicy $commandMailboxPolicy,
        private EventFactory $eventFactory,
        private RunTracer $tracer,
        private PreLlmCompactionGuardInterface $preLlmCompactionGuard,
        private LlmInputDigestCodec $llmInputDigestCodec,
    ) {
    }

    public function supports(object $message): bool
    {
        return $message instanceof AdvanceRun;
    }

    public function handle(object $message, RunState $state): HandlerResult
    {
        return CommandMailboxCoordinationFactory::finalize($this->prepare($message, $state));
    }

    private function prepare(object $message, RunState $state): HandlerResult
    {
        if (!$message instanceof AdvanceRun) {
            throw new \InvalidArgumentException('AdvanceRunHandler can only handle AdvanceRun messages.');
        }

        $runId = $message->runId();

        // AdvanceRun consumes the exact current turn. A prior committed
        // transition must stop before it drains commands queued afterward.
        if ($message->turnNo() !== $state->turnNo
            || $message->idempotencyKey() === $state->lastAppliedAdvanceKey) {
            return new HandlerResult();
        }

        // AdvanceRun is a successor token. Once it has committed a new active
        // operation, a redelivery must stop before it can drain newer mailbox
        // work or dispatch a second successor.
        if (null !== $state->currentOperation
            && $state->currentOperation->idempotencyKey !== $message->idempotencyKey()) {
            return new HandlerResult();
        }

        // Safety guard: do not advance the run while there are still
        // unresolved tool calls in flight.  An AdvanceRun dispatched
        // before all pending tool results are collected would assemble
        // incomplete prompt history (assistant with tool_calls followed
        // by user/assistant instead of tool results) and cause a provider
        // rejection or orphaned tool blocks.
        //
        // pendingToolCalls is array<string, bool> where false = not yet
        // completed, true = completed.  Any value not true means there
        // is unresolved tool work that must complete first.
        $hasUnresolvedToolCalls = false;
        foreach ($state->pendingToolCalls as $completed) {
            if (true !== $completed) {
                $hasUnresolvedToolCalls = true;
                break;
            }
        }
        if ($hasUnresolvedToolCalls) {
            return new HandlerResult();
        }

        // Terminalize cancellation before draining the mailbox so pending
        // model-visible commands (e.g. AppendMessage) are applied only after
        // AgentEnd(cancelled), not in the same event batch.
        if (RunStatus::Cancelling === $state->status) {
            $eventSpecs = [
                [
                    'type' => RunEventTypeEnum::AgentEnd->value,
                    'payload' => [
                        'reason' => 'cancelled',
                        'advance_idempotency_key' => $message->idempotencyKey(),
                    ],
                ],
            ];

            $events = $this->eventFactory->eventsFromSpecs($runId, $state->turnNo, $state->lastSeq + 1, $eventSpecs);
            $nextState = $state->with([
                'status' => RunStatus::Cancelled,
                'version' => $state->version + 1,
                'lastSeq' => $state->lastSeq + \count($events),
                'isStreaming' => false,
                'pendingToolCalls' => [],
                'pendingShellToolCalls' => [],
                'activeStepId' => null,
                'currentOperation' => null,
                'lastAppliedAdvanceKey' => $message->idempotencyKey(),
            ]);

            $postCommitActions = [];
            $postCommitActions[] = AdvanceRunCoordinationFactory::create($runId, $state->turnNo, 'post-cancel-advance');

            return new HandlerResult(
                nextState: $nextState,
                events: $events,
                postCommitActions: $postCommitActions,
            );
        }

        $mailboxResult = $this->tracer->inSpan('command.application.turn_start_boundary', [
            'run_id' => $runId,
            'turn_no' => $state->turnNo,
            'step_id' => $state->activeStepId,
        ], fn (): CommandApplicationResult => $this->commandMailboxPolicy->applyPendingTurnStartCommands($state))
        ;

        $preparedState = $mailboxResult->state;
        $boundaryEventSpecs = $this->withAdvanceToken($mailboxResult->eventSpecs, $message->idempotencyKey());
        $mailboxEffects = $mailboxResult->effects;

        // Only applied messages or an applied explicit continue authorize revival.
        // Rejections and other boundary bookkeeping must not restart terminal work.
        // Compaction remains maintenance and does not authorize a model turn.
        if ($mailboxResult->deferred || \in_array($preparedState->status, [RunStatus::Completed, RunStatus::Failed, RunStatus::Cancelled, RunStatus::WaitingHuman], true)) {
            $hasContinuation = false;
            foreach ($boundaryEventSpecs as $spec) {
                if (RunEventTypeEnum::AgentCommandApplied->value === $spec['type']
                    && (\is_array($spec['payload']['message'] ?? null) || 'continue' === ($spec['payload']['kind'] ?? null))) {
                    $hasContinuation = true;
                    break;
                }
            }

            if ($hasContinuation) {
                $preparedState = $preparedState->with([
                    'status' => RunStatus::Running,
                    'errorMessage' => null,
                    // Follow-up / steer / append abandon outstanding human waits so
                    // a newly displayed question cannot sit behind an orphaned one.
                    'pendingHumanInputRequests' => [],
                ]);
            // Fall through to the turn-advance code below.
            } else {
                if ([] === $boundaryEventSpecs) {
                    return new HandlerResult();
                }

                $events = $this->eventFactory->eventsFromSpecs($runId, $preparedState->turnNo, $state->lastSeq + 1, $boundaryEventSpecs);
                $nextState = $preparedState->with([
                    'version' => $state->version + 1,
                    'lastSeq' => $state->lastSeq + \count($events),
                    'lastAppliedAdvanceKey' => $message->idempotencyKey(),
                ]);

                return new HandlerResult(
                    nextState: $nextState,
                    events: $events,
                    effects: $mailboxEffects,
                );
            }
        }

        // If the mailbox drained a compact command, do NOT advance the turn.
        // Compaction replaces RunState.messages and the CompactRunHandler
        // will emit its own events.  We still commit the AgentCommandApplied
        // events from the mailbox drain, and pass the CompactRun effect
        // through for post-commit coordination dispatch.
        if ([] !== $mailboxEffects) {
            $events = $this->eventFactory->eventsFromSpecs($runId, $preparedState->turnNo, $state->lastSeq + 1, $boundaryEventSpecs);
            $nextState = $preparedState->with([
                'version' => $state->version + 1,
                'lastSeq' => $state->lastSeq + \count($events),
                'lastAppliedAdvanceKey' => $message->idempotencyKey(),
            ]);

            return new HandlerResult(
                nextState: $nextState,
                events: $events,
                effects: $mailboxEffects,
            );
        }

        // Compaction guard: while a compaction is active, do NOT advance
        // the turn.  The CompactionStepResultHandler will dispatch
        // AdvanceRun when the async worker completes, at which point the
        // status will be Running (not Compacting) and turn advancement
        // proceeds normally.  Advancing here would emit turn_advanced and
        // history_position_set mid-compaction, confusing the event log.
        if (RunStatus::Compacting === $preparedState->status) {
            if ([] === $boundaryEventSpecs) {
                return new HandlerResult();
            }

            $events = $this->eventFactory->eventsFromSpecs($runId, $preparedState->turnNo, $state->lastSeq + 1, $boundaryEventSpecs);

            return new HandlerResult(
                nextState: $preparedState->with([
                    'version' => $state->version + 1,
                    'lastSeq' => $state->lastSeq + \count($events),
                    'lastAppliedAdvanceKey' => $message->idempotencyKey(),
                ]),
                events: $events,
            );
        }

        // RunMessageProcessor serializes turn advancement under the run lock.
        // RunState.lastSeq is rebuilt from the global canonical event high-water,
        // so discarded-history turn numbers cannot collide with this next turn.
        $nextTurnNo = max($state->lastSeq, $preparedState->turnNo) + 1;
        $nextStepId = $message->stepId();

        // Pre-LLM compaction guard: when the coding-agent-side policy
        // determines auto-compaction should run before the next LLM call,
        // emit a CompactRun effect instead of ExecuteLlmStep.  This keeps
        // the run from advancing until compaction completes (the next
        // AdvanceRun after compaction will proceed normally).
        //
        // Completed tool batches are safe boundaries too: the unresolved-tool
        // and human-wait guards above have already stopped incomplete work.
        // Hold the next request with continuation intent so compaction does
        // not require a final assistant answer or another user command.
        $shouldCompact = $this->tracer->inSpan('compaction.pre_llm_guard', [
            'run_id' => $runId,
            'turn_no' => $nextTurnNo,
        ], fn (): bool => $this->preLlmCompactionGuard->shouldCompactBeforeLlmStep(
            $runId,
            $nextTurnNo,
            $preparedState->messages,
            $preparedState->activeStepId,
            $preparedState->model,
        ));

        if ($shouldCompact) {
            $compactStepId = \sprintf('compact-%d', hrtime(true));

            // Pre-LLM guard: this compaction is holding a pending LLM turn.
            // After successful compaction, the conversation must continue
            // (AdvanceRun effect) so the LLM turn can proceed on the
            // compacted context.
            // CompactRun validates against the state turn at handling time.
            // This request holds the next LLM turn but does not advance the
            // state turn until that LLM execution is actually scheduled.
            $compactRequestTurnNo = $preparedState->turnNo;
            $compactEffect = new CompactRun(
                runId: $runId,
                turnNo: $compactRequestTurnNo,
                stepId: $compactStepId,
                attempt: 1,
                idempotencyKey: hash('sha256', \sprintf('%s|compact|%d|%s', $runId, $compactRequestTurnNo, $compactStepId)),
                trigger: CompactionTriggerEnum::Auto->value,
                continueAfterCompaction: true,
            );

            // Persist the request separately from actual compaction start:
            // the CompactRun effect can be lost after commit, while replay
            // must still reject this already-applied AdvanceRun before it
            // drains a newer mailbox command.
            $compactionRequestSpecs = [
                ...$boundaryEventSpecs,
                [
                    'type' => RunEventTypeEnum::ContextCompactionRequested->value,
                    'payload' => [
                        'step_id' => $compactStepId,
                        'turn_no' => $nextTurnNo,
                        'request_idempotency_key' => $compactEffect->idempotencyKey(),
                        'advance_idempotency_key' => $message->idempotencyKey(),
                        'trigger' => CompactionTriggerEnum::Auto->value,
                    ],
                ],
            ];
            $events = $this->eventFactory->eventsFromSpecs(
                $runId,
                $preparedState->turnNo,
                $state->lastSeq + 1,
                $compactionRequestSpecs,
            );

            $compactedState = $preparedState->with([
                'version' => $state->version + 1,
                'lastSeq' => $state->lastSeq + \count($events),
                'lastAppliedAdvanceKey' => $message->idempotencyKey(),
            ]);

            return new HandlerResult(
                nextState: $compactedState,
                events: $events,
                effects: [$compactEffect],
            );
        }

        $effect = new ExecuteLlmStep(
            runId: $runId,
            turnNo: $nextTurnNo,
            stepId: $nextStepId,
            attempt: 1,
            idempotencyKey: hash('sha256', \sprintf('%s|llm|%d|%s', $runId, $nextTurnNo, $nextStepId)),
            toolsRef: \sprintf('toolset:run:%s:turn:%d', $runId, $nextTurnNo),
            messages: $preparedState->messages,
        );

        // Fingerprint the prepared input on its start record, synchronously under
        // the owner lock. The record carries the digest, never history bodies.
        $digest = $this->tracer->inSpan('llm_input.digest', ['run_id' => $runId, 'turn_no' => $nextTurnNo], fn () => $this->llmInputDigestCodec->digest($effect));
        $llmInput = null === $digest->digest
            ? ['version' => $digest->version, 'ineligible' => $digest->ineligibility?->value]
            : ['version' => $digest->version, 'digest' => $digest->digest, 'tools_ref' => $effect->toolsRef];
        // Proven input travels as a reference to its start record; anything else
        // keeps the full ExecuteLlmStep. Decided here, never after delivery.
        if (null !== $digest->digest) {
            $effect = new ExecuteLlmStepReference($runId, $nextTurnNo, $nextStepId, 1, $effect->idempotencyKey(), $effect->toolsRef, $digest->version, $digest->digest);
        }

        $previousTurnNo = $preparedState->turnNo > 0 ? $preparedState->turnNo : null;
        // Only a single applied command can supply unambiguous turn-opening provenance.
        $applied = array_values(array_filter($boundaryEventSpecs, static fn (array $spec): bool => RunEventTypeEnum::AgentCommandApplied->value === $spec['type']));
        $inputMetadata = 1 === \count($applied) ? ($applied[0]['payload']['consumption_metadata'] ?? null) : null;

        $eventSpecs = [
            ...$boundaryEventSpecs,
            [
                'type' => RunEventTypeEnum::TurnAdvanced->value,
                'turn_no' => $nextTurnNo,
                'payload' => [
                    'step_id' => $nextStepId,
                    'turn_no' => $nextTurnNo,
                    ...(null === $inputMetadata ? [] : ['input_consumption_metadata' => $inputMetadata]),
                    ...($state->status->isTerminal() ? ['resumes_execution' => true] : []),
                    'operation_attempt' => 1,
                    'operation_idempotency_key' => $effect->idempotencyKey(),
                    'advance_idempotency_key' => $message->idempotencyKey(),
                    'llm_input' => $llmInput,
                ],
            ],
            [
                'type' => RunEventTypeEnum::HistoryPositionSet->value,
                'turn_no' => $nextTurnNo,
                'payload' => [
                    'position_turn_no' => $nextTurnNo,
                    'previous_position_turn_no' => $previousTurnNo,
                    'reason' => 'continue',
                ],
            ],
        ];

        $events = $this->eventFactory->eventsFromSpecs($runId, $preparedState->turnNo, $state->lastSeq + 1, $eventSpecs);

        $nextState = $preparedState->with([
            'status' => RunStatus::Running,
            'version' => $state->version + 1,
            'turnNo' => $nextTurnNo,
            'lastSeq' => $state->lastSeq + \count($events),
            'isStreaming' => false,
            'activeStepId' => $nextStepId,
            'currentOperation' => new CurrentOperationDTO(
                $nextTurnNo,
                $nextStepId,
                1,
                $effect->idempotencyKey(),
            ),
            'lastAppliedAdvanceKey' => $message->idempotencyKey(),
        ]);

        return new HandlerResult(
            nextState: $nextState,
            events: $events,
            effects: [$effect],
        );
    }

    /**
     * @param list<array{type: string, payload: array<string, mixed>, turn_no?: int}> $eventSpecs
     *
     * @return list<array{type: string, payload: array<string, mixed>, turn_no?: int}>
     */
    private function withAdvanceToken(array $eventSpecs, string $idempotencyKey): array
    {
        return array_map(
            static fn (array $eventSpec): array => [
                ...$eventSpec,
                'payload' => [...$eventSpec['payload'], 'advance_idempotency_key' => $idempotencyKey],
            ],
            $eventSpecs,
        );
    }
}
