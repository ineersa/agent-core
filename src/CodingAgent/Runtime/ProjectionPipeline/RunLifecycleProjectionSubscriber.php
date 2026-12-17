<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\ProjectionPipeline;

use Ineersa\CodingAgent\Runtime\Projection\ActivityTimeFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Projects run lifecycle terminal events (completed, failed, cancelled)
 * into transcript blocks.
 *
 * Contributes to {@see TranscriptProjector} via Symfony EventDispatcher.
 */
final readonly class RunLifecycleProjectionSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            RuntimeEventTypeEnum::RunStarted->value => 'onStart',
            RuntimeEventTypeEnum::TurnStarted->value => 'onStart',
            RuntimeEventTypeEnum::ToolExecutionFailed->value => 'onToolFailure',
            RuntimeEventTypeEnum::ToolExecutionCancelled->value => 'onToolFailure',
            RuntimeEventTypeEnum::RunFailed->value => [['onRunFailed'], ['onEnd', -1]],
            RuntimeEventTypeEnum::RunCompleted->value => [['onRunCompleted'], ['onEnd', -1]],
            RuntimeEventTypeEnum::RunCancelled->value => ['onEnd', -1],
        ];
    }

    public function onStart(TranscriptProjectionEvent $event): void
    {
        // TurnAdvanced also fires between tool batches. Only agent_end closes the user's turn.
        $start = $event->payload()['started_at'] ?? null;
        if (\is_int($start)) {
            $event->state->activeSince ??= $start;
        }
    }

    public function onToolFailure(TranscriptProjectionEvent $event): void
    {
        // Standalone shell agent_end means the shell settled, not that it succeeded.
        // Its Bash card already reports the actual failure and duration.
        if (true === ($event->payload()['standalone'] ?? false)) {
            $event->state->activeSince = null;
        }
    }

    public function onEnd(TranscriptProjectionEvent $event): void
    {
        $start = $event->state->activeSince;
        $event->state->activeSince = null;
        $end = $event->payload()['ended_at'] ?? null;
        if (null === $start || !\is_int($end)) {
            return;
        }
        $elapsed = ActivityTimeFormatter::elapsed($start, $end);
        $summary = match ($event->type()) {
            RuntimeEventTypeEnum::RunFailed->value => 'Failed after '.$elapsed.' · ',
            RuntimeEventTypeEnum::RunCancelled->value => 'Cancelled after '.$elapsed.' · ',
            default => 'Worked for '.$elapsed.' · done ',
        };
        $event->state->addBlock(new TranscriptBlock(
            'turn_summary_'.$event->runtimeEvent->seq, TranscriptBlockKindEnum::System,
            $event->runId(), $event->state->nextSeq(), $summary.ActivityTimeFormatter::local($end), ['style' => 'muted'],
        ));
    }

    public function onRunCompleted(TranscriptProjectionEvent $event): void
    {
        $event->state->removeOrphanedToolCallBlocks($event->runId());
        $event->state->markAssistantMessagesCompleted($event->runId());
        $event->state->cancelPendingQuestions($event->runId());
    }

    public function onRunFailed(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $runId = $event->runId();

        $error = (string) ($p['error'] ?? '');
        $messageType = (string) ($p['message_type'] ?? '');

        // Build a user-visible error message.
        $parts = ['Run failed'];
        if ('' !== $error) {
            // Strip class prefix from the error if it's a fully-qualified
            // exception message like "Namespace\Exception: message"
            $displayError = $error;
            if ('' !== $messageType) {
                $displayError = \sprintf('Processing %s: %s', $messageType, $error);
            }
            $parts[] = $displayError;
        }

        $text = implode(': ', $parts);

        $state->removeOrphanedToolCallBlocks($runId);
        $state->removeActiveStreamingBlocks($runId, retainInterruptedToolResults: true);
        $state->markAssistantMessagesCompleted($runId);
        $state->cancelPendingQuestions($runId);

        $state->addBlock(new TranscriptBlock(
            id: 'run_failed_'.$state->nextSeq(),
            kind: TranscriptBlockKindEnum::Error,
            runId: $runId,
            seq: $state->nextSeq(),
            text: $text,
            meta: [
                'error' => $error,
                'message_type' => $messageType,
                'reason' => (string) ($p['reason'] ?? ''),
            ],
            streaming: false,
        ));
    }
}
