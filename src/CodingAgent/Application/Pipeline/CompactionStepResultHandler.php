<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\AdvanceRunCoordinationFactory;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\RunMessageHandler;
use Ineersa\AgentCore\Application\Pipeline\RunMessageHandlerLogComponentInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\Compaction\CompactionPrepareResult;
use Ineersa\AgentCore\Contract\Compaction\CompactionServiceInterface;
use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\AgentCore\Domain\Coordination\DispatchCoordinationMessageDTO;
use Ineersa\AgentCore\Domain\Event\EventFactory;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\CompactionStepResult;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Handles {@see CompactionStepResult} messages from async compaction workers.
 *
 * Validates staleness, processes the summary text through the compaction
 * service, and emits either context_compacted (replacing messages) or
 * context_compaction_failed (preserving messages).
 *
 * Lives in CodingAgent because it depends on CompactionServiceInterface
 * for building the compacted message list.
 */
final class CompactionStepResultHandler implements RunMessageHandler, RunMessageHandlerLogComponentInterface
{
    public function __construct(
        private CompactionServiceInterface $compactionService,
        private EventFactory $eventFactory,
        private CommandStoreInterface $commandStore,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function getLogComponent(): string
    {
        return 'compaction';
    }

    public function supports(object $message): bool
    {
        return $message instanceof CompactionStepResult;
    }

    public function handle(object $message, RunState $state): HandlerResult
    {
        if (!$message instanceof CompactionStepResult) {
            throw new \InvalidArgumentException('CompactionStepResultHandler can only handle CompactionStepResult messages.');
        }

        $runId = $message->runId();

        // Exact active-operation validation makes completed, stale, and
        // wrong-attempt redeliveries pure no-ops. A stale result must never
        // manufacture context_compaction_failed after the real lifecycle ended.
        if (!\in_array($state->status, [RunStatus::Compacting, RunStatus::Cancelling], true)
            || $state->turnNo !== $message->turnNo()
            || $state->activeStepId !== $message->stepId()
            || null === $state->currentOperation
            || !$state->currentOperation->matches(
                $message->turnNo(),
                $message->stepId(),
                $message->attempt(),
                $message->idempotencyKey(),
            )) {
            return new HandlerResult();
        }

        // Error from model invocation → emit failure, preserve messages.
        // Prefer the sanitised user_message from the error classifier
        // (LlmPlatformAdapter::errorResult() → LlmProviderErrorClassifier)
        // to avoid surfacing raw provider exception text in the TUI.
        // The raw message is still stored for diagnostics/logging.
        if (null !== $message->error) {
            $this->logger->error('Compaction model invocation failed.', [
                'session_id' => $runId,
                'component' => 'compaction',
                'event_type' => 'compaction.failed',
                'run_id' => $runId,
                'step_id' => $message->stepId(),
                'error_code' => $message->error['code'] ?? 'unknown',
                'retryable' => (bool) ($message->error['retryable'] ?? false),
                'error' => \is_string($message->error['message'] ?? null) ? DiagnosticMessageSanitizer::sanitize($message->error['message']) : null,
                'has_user_message' => isset($message->error['user_message']) && '' !== $message->error['user_message'],
            ]);
            $userMessage = \is_string($message->error['user_message'] ?? null) && '' !== $message->error['user_message']
                ? $message->error['user_message']
                : (\is_string($message->error['message'] ?? null) && '' !== $message->error['message']
                    ? $message->error['message']
                    : 'Summarization model call failed.');

            return $this->fail($state, $message, 'model_error', $userMessage);
        }

        // Empty or whitespace-only summary → emit failure, preserve messages.
        $summaryText = \is_string($message->summaryText) ? trim($message->summaryText) : '';

        if ('' === $summaryText) {
            $this->logger->info('Compaction produced an empty summary.', [
                'session_id' => $runId,
                'component' => 'compaction',
                'event_type' => 'compaction.failed',
                'run_id' => $runId,
                'reason' => 'empty_summary',
                'step_id' => $message->stepId(),
            ]);

            return $this->fail($state, $message, 'empty_summary', 'Compaction failed: summarization model returned an empty summary.');
        }

        // Success: build compacted messages and replace RunState.messages.

        $this->logger->info('Compaction applied successfully.', [
            'session_id' => $runId,
            'component' => 'compaction',
            'event_type' => 'compaction.applied',
            'run_id' => $runId,
            'step_id' => $message->stepId(),
            'summary_length' => \strlen($summaryText),
            'messages_compacted' => $message->messagesCompacted,
            'messages_retained' => $message->messagesRetained,
        ]);
        // priorSummaryPresent is synthetic: the summarization prompt already
        // handled the prior compact_summary marker when it was present.
        // buildCompactedMessages only uses it to annotate the new summary
        // message — it does not affect the merged message list.
        $preparation = CompactionPrepareResult::ready(
            messagesToSummarize: [], // Not needed for buildCompactedMessages
            retainedTailMessages: $message->retainedTailMessages,
            tokenEstimateBefore: $message->tokenEstimateBefore,
            messagesCompacted: $message->messagesCompacted,
            messagesRetained: $message->messagesRetained,
            firstRetainedIndex: $message->firstRetainedIndex,
            priorSummaryPresent: false,
        );

        $compactResult = $this->compactionService->buildCompactedMessages(
            $summaryText,
            $preparation,
        );

        // Guard: ineffective compaction — the token estimate did not
        // decrease (or even increased).  The summarization model
        // produced a summary whose overhead exceeded the savings.
        //
        // Session 13 evidence: two auto compactions produced zero
        // token reduction (27316→27464 and 27528→27528) — the handler
        // replaced messages and emitted context_compacted for a useless
        // compaction.
        //
        // Emit context_compaction_failed with reason ineffective_compaction,
        // preserve original messages, and include before/after estimates
        // for diagnostics.  Same continuation/cancelling policy as other
        // failure paths.
        if ($compactResult->tokenEstimateAfter >= $compactResult->tokenEstimateBefore) {
            $this->logger->info('Compaction was ineffective — token estimate did not decrease.', [
                'session_id' => $runId,
                'component' => 'compaction',
                'event_type' => 'compaction.ineffective',
                'run_id' => $runId,
                'step_id' => $message->stepId(),
                'estimated_tokens_before' => $compactResult->tokenEstimateBefore,
                'estimated_tokens_after' => $compactResult->tokenEstimateAfter,
                'messages_compacted' => $compactResult->messagesCompacted,
                'messages_retained' => $compactResult->messagesRetained,
            ]);

            return $this->fail($state, $message, 'ineffective_compaction', 'Compaction did not reduce context size — messages were preserved.', [
                'estimated_tokens_before' => $compactResult->tokenEstimateBefore,
                'estimated_tokens_after' => $compactResult->tokenEstimateAfter,
                'messages_compacted' => $compactResult->messagesCompacted,
                'messages_retained' => $compactResult->messagesRetained,
            ]);
        }

        // Serialize compacted messages to array representation for the
        // context_compacted payload. The replay path reconstructs
        // AgentMessage instances from toArray() output via AgentMessage::fromPayload().
        $serializedMessages = array_map(
            static fn (AgentMessage $msg): array => $msg->toArray(),
            $compactResult->compactedMessages,
        );

        // Resolve Compacting based on continuation intent, NOT trigger.
        // - continueAfterCompaction: the compaction was holding a pending LLM
        //   turn (pre-LLM guard path) → Running so the turn can continue.
        // - maintenance (after-turn hook, manual): the run was already
        //   terminal before compaction → Completed.
        // - Cancelling: user cancelled while compaction was in flight.
        //   Cancellation always wins → Cancelled; the held turn never resumes.
        $finalStatus = match (true) {
            RunStatus::Cancelling === $state->status => RunStatus::Cancelled,
            $message->continueAfterCompaction => RunStatus::Running,
            default => RunStatus::Completed,
        };

        // Build event specs: context_compacted FIRST, then optional
        // agent_end LAST so terminal Cancelled wins in replay.
        $successSpecs = [[
            'type' => RunEventTypeEnum::ContextCompacted->value,
            'payload' => [
                'summary_text' => $summaryText,
                'messages' => $serializedMessages,
                'estimated_tokens_before' => $compactResult->tokenEstimateBefore,
                'estimated_tokens_after' => $compactResult->tokenEstimateAfter,
                'messages_compacted' => $compactResult->messagesCompacted,
                'messages_retained' => $compactResult->messagesRetained,
                'first_retained_index' => $compactResult->firstRetainedIndex,
                'model' => $message->model,
                'thinking_level' => $message->modelOptions['thinking_level'] ?? null,
                'trigger' => $message->trigger,
                'continue_after_compaction' => $message->continueAfterCompaction,
                'hook_metadata' => $message->hookMetadata,
            ],
        ]];

        if (RunStatus::Cancelling === $state->status) {
            $successSpecs[] = [
                'type' => RunEventTypeEnum::AgentEnd->value,
                'payload' => ['reason' => 'cancelled'],
            ];
        }

        $events = $this->eventFactory->eventsFromSpecs($runId, $state->turnNo, $state->lastSeq + 1, $successSpecs);

        // Atomically replace RunState.messages with the compacted list.
        $nextState = $state->with([
            'status' => $finalStatus,
            'lastSeq' => $state->lastSeq + \count($events),
            'messages' => $compactResult->compactedMessages,
            'activeStepId' => null,
            'currentOperation' => null,
            'lastAppliedCompactionKey' => $message->idempotencyKey(),
        ]);

        // Continue the LLM turn ONLY when the compaction was holding a
        // pending turn open (pre-LLM guard path) AND cancellation has NOT
        // been requested.  After-turn maintenance and manual /compact must
        // NOT auto-continue — the run is already terminal and the user is
        // expected to follow-up manually.
        // An ended run is still woken when a message was queued during
        // compaction: nothing else drains it.
        $effects = [];
        $postCommitActions = [];
        if (RunStatus::Cancelling !== $state->status && $message->continueAfterCompaction) {
            $continueStepId = \sprintf('advance-%d', hrtime(true));
            $effects[] = new AdvanceRun(
                runId: $runId,
                turnNo: $state->turnNo,
                stepId: $continueStepId,
                attempt: 1,
                idempotencyKey: hash('sha256', \sprintf('%s|advance|%d|%s', $runId, $state->turnNo, $continueStepId)),
            );
        } else {
            $postCommitActions = $this->wakeForQueuedMessages($state);
        }

        return new HandlerResult(
            nextState: $nextState,
            events: $events,
            effects: $effects,
            postCommitActions: $postCommitActions,
        );
    }

    /**
     * Commands are queued under the run lock this handler holds, so none can be missed.
     * An empty mailbox must not advance: that discards the turns behind a history selection.
     *
     * @return list<DispatchCoordinationMessageDTO>
     */
    private function wakeForQueuedMessages(RunState $state): array
    {
        return 0 === $this->commandStore->countPending($state->runId) ? []
            : [AdvanceRunCoordinationFactory::create($state->runId, $state->turnNo, 'post-compaction-advance')];
    }

    /**
     * Record a failed compaction: original messages stay, the step is cleared.
     *
     * @param array<string, mixed> $details additional failure payload
     */
    private function fail(RunState $state, CompactionStepResult $message, string $reason, string $userMessage, array $details = []): HandlerResult
    {
        $runId = $message->runId();

        // context_compaction_failed FIRST, then optional agent_end LAST so
        // terminal Cancelled wins in replay.
        $specs = [[
            'type' => RunEventTypeEnum::ContextCompactionFailed->value,
            'payload' => [
                'reason' => $reason,
                'message' => $userMessage,
                'messages_replaced' => false,
                'step_id' => $message->stepId(),
                'model' => $message->model,
                'thinking_level' => $message->modelOptions['thinking_level'] ?? null,
                'trigger' => $message->trigger,
                'continue_after_compaction' => $message->continueAfterCompaction,
                ...$details,
            ],
        ]];

        // When the compaction was holding a pending LLM turn (pre-LLM guard),
        // the run stays Running and AdvanceRun lets that turn proceed on the
        // original (uncompacted) messages. The pre-LLM guard's turn-level dedup
        // prevents immediate re-fire. Maintenance compaction (after-turn hook,
        // manual) returns to terminal.
        //
        // If cancel was accepted during compaction, the incoming state is
        // Cancelling: the held turn is dropped and the run becomes Cancelled.
        // A run that ends here is woken only to drain messages queued meanwhile.
        $effects = [];
        if (RunStatus::Cancelling === $state->status) {
            $finalStatus = RunStatus::Cancelled;
            $specs[] = [
                'type' => RunEventTypeEnum::AgentEnd->value,
                'payload' => ['reason' => 'cancelled'],
            ];
        } elseif ($message->continueAfterCompaction) {
            $finalStatus = RunStatus::Running;
            $continueStepId = \sprintf('advance-%d', hrtime(true));
            $effects[] = new AdvanceRun(
                runId: $runId,
                turnNo: $state->turnNo,
                stepId: $continueStepId,
                attempt: 1,
                idempotencyKey: hash('sha256', \sprintf('%s|advance|%d|%s', $runId, $state->turnNo, $continueStepId)),
            );
        } else {
            $finalStatus = RunStatus::Completed;
        }

        $events = $this->eventFactory->eventsFromSpecs($runId, $state->turnNo, $state->lastSeq + 1, $specs);

        $postCommitActions = RunStatus::Running === $finalStatus ? [] : $this->wakeForQueuedMessages($state);

        return new HandlerResult(
            nextState: $state->with([
                'status' => $finalStatus,
                'lastSeq' => $state->lastSeq + \count($events),
                'activeStepId' => null,
                'currentOperation' => null,
                'lastAppliedCompactionKey' => $message->idempotencyKey(),
            ]),
            events: $events,
            effects: $effects,
            postCommitActions: $postCommitActions,
        );
    }
}
