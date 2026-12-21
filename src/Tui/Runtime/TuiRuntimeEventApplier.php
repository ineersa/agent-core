<?php

declare(strict_types=1);

namespace Ineersa\Tui\Runtime;

use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Config\Ai\AiModelReference;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeTransportException;
use Ineersa\CodingAgent\Runtime\Contract\TranscriptProjectorInterface;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\Tui\Runtime\DTO\FooterInvocationDTO;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * Reduces non-transcript TUI session state from runtime events.
 *
 * Live RuntimeEventPoller applies events after the owner-produced bootstrap.
 * History-position transcript blocks are
 * assigned wholesale from SessionTranscriptProviderInterface, not from this projector.
 *
 * Wire array {@code subagent_progress} is denormalized once here before the typed
 * snapshot reaches {@see SubagentLiveCatalog}. Malformed present payloads fail visibly.
 */
final readonly class TuiRuntimeEventApplier
{
    private TuiBootstrapAssembler $bootstrap;

    public function __construct(
        private TranscriptProjectorInterface $projector,
        private DenormalizerInterface $denormalizer,
        // Only the main view projects the session footer; live children have their own model display.
        private ?ModelResolver $modelResolver,
    ) {
        $this->bootstrap = new TuiBootstrapAssembler($denormalizer);
    }

    /** Protocol events never enter the ordinary transcript reducer. */
    public function applyBootstrap(TuiSessionState $state, AgentSessionClient $client, RuntimeEvent $event, ?callable $onMounted): bool
    {
        if (!\in_array($event->type, ['bootstrap.available', 'bootstrap.frame', 'bootstrap.end', 'session.ready'], true)) {
            return false;
        }
        $mounted = $this->bootstrap->accept($state, $event);
        if (null === $mounted) {
            return true;
        }
        if (null === $onMounted) {
            throw new RuntimeTransportException('Bootstrap requires a mounted transcript consumer.');
        }
        $data = $mounted['resume'];
        $status = $data['status'] ?? null;
        $runStatus = \is_string($status) ? RunStatus::tryFrom($status) : null;
        if (null === $runStatus
            || !\is_bool($data['is_shell_run'] ?? null) || !\is_int($data['turn_no'] ?? null)
            || $data['turn_no'] < 0 || !\is_array($data['usage'] ?? null) || !\is_array($data['queued_messages'] ?? null)) {
            throw new RuntimeTransportException('Invalid bootstrap resume metadata.');
        }
        if (\array_key_exists('editor_prompt_text', $data) && !\is_string($data['editor_prompt_text'])) {
            throw new RuntimeTransportException('Invalid bootstrap editor prompt.');
        }
        $usage = new UsageProjection();
        foreach (['inputTokens', 'outputTokens', 'turnOutputTokens', 'latestInputTokens', 'cacheReadTokens', 'cacheCreationTokens'] as $key) {
            if (!\is_int($data['usage'][$key] ?? null) || $data['usage'][$key] < 0) {
                throw new RuntimeTransportException('Invalid bootstrap usage metadata.');
            }
            $usage->$key = $data['usage'][$key];
        }
        if (!\is_bool($data['usage']['hasCacheTelemetry'] ?? null) || !is_numeric($data['usage']['totalCost'] ?? null)) {
            throw new RuntimeTransportException('Invalid bootstrap cost metadata.');
        }
        $usage->hasCacheTelemetry = $data['usage']['hasCacheTelemetry'];
        $usage->totalCost = (float) $data['usage']['totalCost'];
        // Digit-only identities become integer PHP array keys after JSON decoding.
        foreach ($data['queued_messages'] as $text) {
            if (!\is_string($text)) {
                throw new RuntimeTransportException('Invalid bootstrap pending message.');
            }
        }
        $catalog = new SubagentLiveCatalog();
        foreach ($mounted['blocks'] as $block) {
            $progress = $block->meta['subagent_progress'] ?? null;
            if (\is_array($progress)) {
                $progress = $this->denormalizer->denormalize($progress, SubagentProgressSnapshotDTO::class);
            }
            if ($progress instanceof SubagentProgressSnapshotDTO) {
                $catalog->ingestSnapshot($progress);
            }
        }
        // No partial blocks, usage, catalog or durable cursor become visible before
        // checksum validation and metadata decoding have both succeeded.
        $state->activeSince = \is_int($data['active_since'] ?? null) ? $data['active_since'] : null;
        $this->projector->replaceProjectedBlocks($mounted['blocks'], $state->activeSince);
        $state->replaceTranscript($mounted['blocks']);
        $state->usage = $usage;
        $state->subagentLiveCatalog = $catalog;
        $state->queuedUserMessages = $data['queued_messages'];
        if (\array_key_exists('editor_prompt_text', $data)) {
            $state->pendingEditorPromptText = $data['editor_prompt_text'];
        }
        $state->isShellRun = $data['is_shell_run'];
        $state->activity = match ($runStatus) {
            RunStatus::Queued => RunActivityStateEnum::Starting,
            RunStatus::Completed => RunActivityStateEnum::Completed,
            RunStatus::Cancelled => RunActivityStateEnum::Cancelled,
            RunStatus::Failed => RunActivityStateEnum::Failed,
            RunStatus::Running => RunActivityStateEnum::Running,
            RunStatus::WaitingHuman => RunActivityStateEnum::WaitingHuman,
            RunStatus::Cancelling => RunActivityStateEnum::Cancelling,
            RunStatus::Compacting => RunActivityStateEnum::Compacting,
        };
        $state->isCompacting = RunStatus::Compacting === $runStatus;
        $state->lastSeq = $mounted['cut']->canonicalSeq;
        $state->bootstrapMounted = true;
        $onMounted();
        $client->acknowledgeBootstrap($mounted['cut']->toArray());

        return true;
    }

    public function releaseBootstrap(): void
    {
        $this->bootstrap->release();
    }

    /**
     * @param bool $replayMode when true, per-turn timing uses replay-safe reset (no wall-clock t/s)
     */
    public function apply(TuiSessionState $state, RuntimeEvent $event, bool $replayMode = false): void
    {
        // The run-control pipe can deliver a completion before the LLM pipe
        // delivers its start. Tool execution keeps the run nonterminal meanwhile.
        if (RuntimeEventTypeEnum::AssistantMessageStarted->value === $event->type
            && $event->runId === $state->sessionId
            && null !== $state->lastCompletedAssistantStepId
            && $state->lastCompletedAssistantStepId === ($event->payload['step_id'] ?? null)) {
            return;
        }

        if (RuntimeEventTypeEnum::TurnStarted->value === $event->type) {
            if ($replayMode) {
                $state->usage->resetTurnForReplay();
            } else {
                $state->usage->resetTurn();
            }
        } elseif (RuntimeEventTypeEnum::LlmRequestRetrying->value === $event->type) {
            $state->footerInvocation = null;
            $attempt = \is_int($event->payload['attempt'] ?? null) ? $event->payload['attempt'] : 0;
            $maxAttempts = \is_int($event->payload['max_attempts'] ?? null) ? $event->payload['max_attempts'] : 0;
            $delayMs = \is_int($event->payload['delay_ms'] ?? null) ? $event->payload['delay_ms'] : 0;
            $reason = \is_string($event->payload['reason'] ?? null) && '' !== $event->payload['reason']
                ? $event->payload['reason']
                : 'LLM provider request failed.';
            $delayLabel = $delayMs >= 1000
                ? \sprintf('%.1fs', $delayMs / 1000)
                : \sprintf('%dms', $delayMs);
            $state->llmRetryWorkingMessage = \sprintf(
                'Retrying LLM %d/%d in %s — %s',
                max(1, $attempt),
                max(1, $maxAttempts),
                $delayLabel,
                mb_substr($reason, 0, 120),
            );
        } elseif (RuntimeEventTypeEnum::AssistantMessageStarted->value === $event->type
            || RuntimeEventTypeEnum::AssistantTextStarted->value === $event->type
            || RuntimeEventTypeEnum::AssistantThinkingStarted->value === $event->type
        ) {
            $state->llmRetryWorkingMessage = null;
        } elseif (RuntimeEventTypeEnum::AssistantMessageCompleted->value === $event->type) {
            $state->usage->accumulate($event);
        }

        if (RuntimeEventTypeEnum::RunHistoryPositionChanged->value === $event->type) {
            // Reset live projector for post-position events in the same poll batch.
            // Position transcript blocks are assigned wholesale by RuntimeEventPoller
            // from SessionTranscriptProvider (isolated projector).
            $state->activeSince = null;
            $this->projector->reset();

            $state->footerInvocation = null;
            $state->lastCompletedAssistantStepId = null;
            $state->activity = RunActivityStateEnum::Idle;
            $state->queuedFollowUps = [];
            $state->pendingEditorRestoreText = null;
            // Discarded-tail queued steer/follow-up commands must not keep rendering
            // as pending after history selection/resume to an earlier position.
            $state->queuedUserMessages = [];

            return;
        }

        if (RuntimeEventTypeEnum::CompactionStarted->value === $event->type) {
            $state->isCompacting = true;
        } elseif (
            RuntimeEventTypeEnum::CompactionCompleted->value === $event->type
            || RuntimeEventTypeEnum::CompactionFailed->value === $event->type
            || (RuntimeEventTypeEnum::CommandRejected->value === $event->type
                && 'compact' === ($event->payload['commandType'] ?? null)
                && RunActivityStateEnum::Compacting !== $state->activity)
        ) {
            $state->isCompacting = false;
        }

        $state->activity = ActivityStateMachine::transition($state->activity, $event);

        if (\in_array($event->type, [
            RuntimeEventTypeEnum::RunCancelled->value,
            RuntimeEventTypeEnum::TurnCancelled->value,
            RuntimeEventTypeEnum::RunFailed->value,
            RuntimeEventTypeEnum::TurnFailed->value,
        ], true)) {
            // Cancel/fail terminals drop any still-pending queued commands from the
            // ending turn; they will not be applied on the discarded tail.
            $state->queuedUserMessages = [];
            $state->llmRetryWorkingMessage = null;
            $state->isCompacting = false;
        }

        if (\in_array($event->type, [RuntimeEventTypeEnum::RunFailed->value, RuntimeEventTypeEnum::TurnFailed->value], true)
            && [] !== $state->queuedFollowUps) {
            // Failure must not start another turn or leave hidden input that a
            // later compaction could dispatch. Return it to the user's editor.
            $this->restoreDeferredInput($state);
        }

        // After terminal activity, ignore stale seq=0 assistant/tool stream
        // events entirely (queued messages, subagent progress, transcript).
        // Sequenced continuation events still flow normally.
        if ($state->activity->isTerminal()
            && 0 === $event->seq
            && (
                str_starts_with($event->type, 'assistant.')
                || str_starts_with($event->type, 'tool_call.')
                || str_starts_with($event->type, 'tool_execution.')
            )) {
            return;
        }

        // A fast response can reach the TUI as a completion alone: the process
        // buffer coalesces transient stream events behind that durable checkpoint.
        if (!$replayMode && $state->sessionReady && $event->runId === $state->sessionId
            && \in_array($event->type, [RuntimeEventTypeEnum::AssistantMessageStarted->value, RuntimeEventTypeEnum::AssistantMessageCompleted->value], true)) {
            $completed = RuntimeEventTypeEnum::AssistantMessageCompleted->value === $event->type;
            if ($completed) {
                $messageId = $event->payload['message_id'] ?? null;
                $state->lastCompletedAssistantStepId = \is_string($messageId) && '' !== $messageId ? $messageId : null;
            }
            $model = $event->payload['model'] ?? null;
            $reasoning = $event->payload['reasoning'] ?? null;
            $state->footerInvocation = null;
            if (\is_string($model) && '' !== $model) {
                // Match selection colours on models without effort controls. Never
                // resolve the selection here: it may have changed during the call.
                $level = \is_string($reasoning) ? trim($reasoning) : '';
                $state->footerInvocation = new FooterInvocationDTO(
                    $model,
                    '' === $level ? '' : ($this->modelResolver?->effectiveDisplayReasoning($level, AiModelReference::tryParse($model)) ?? $level),
                    $completed,
                );
            }
        }

        $state->applyQueuedUserMessageEvent($event);
        $this->ingestSubagentProgress($state, $event);
        $this->projector->accept($event);
        $state->activeSince = $this->projector->activeSince();
    }

    public function restoreDeferredInput(TuiSessionState $state): void
    {
        if ([] === $state->queuedFollowUps) {
            return;
        }
        $text = implode("\n\n", $state->queuedFollowUps);
        $state->pendingEditorRestoreText = null === $state->pendingEditorRestoreText
            ? $text
            : $state->pendingEditorRestoreText."\n\n".$text;
        $state->queuedFollowUps = [];
    }

    /**
     * Drain projector dirty changes for ordinary live polls.
     *
     * Prefer drainProjectedChanges() on the hot path so finalized
     * history is not re-materialized every tick.
     */
    public function drainProjectedChanges(): TranscriptChangeSet
    {
        return $this->projector->drainChanges();
    }

    /**
     * Hydrate the live projector from an isolated history-position snapshot.
     *
     * Does not mutate usage/activity. Clears projector dirty tracking so the
     * next drain only sees post-position events. Subsequent compaction can find
     * prior compaction.completed markers in the hydrated blocks.
     *
     * @param list<TranscriptBlock> $blocks
     */
    public function hydrateProjectedTranscript(array $blocks): void
    {
        $this->projector->replaceProjectedBlocks($blocks);
    }

    private function ingestSubagentProgress(TuiSessionState $state, RuntimeEvent $event): void
    {
        if (!str_contains($event->type, 'tool_execution')) {
            return;
        }

        if (!\array_key_exists('subagent_progress', $event->payload)) {
            return;
        }

        $progress = $event->payload['subagent_progress'];
        if (!\is_array($progress)) {
            throw new \InvalidArgumentException('subagent_progress payload must be an array when present.');
        }

        /** @var SubagentProgressSnapshotDTO $snapshot */
        $snapshot = $this->denormalizer->denormalize($progress, SubagentProgressSnapshotDTO::class);
        $state->subagentLiveCatalog->ingestSnapshot($snapshot);
    }
}
