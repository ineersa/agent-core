<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\ProjectionPipeline;

use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Projects cancellation events into Cancelled transcript blocks.
 * Finalizes streaming blocks before appending cancellation blocks.
 */
final readonly class CancellationProjectionSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            RuntimeEventTypeEnum::CancellationRequested->value => 'onCancellationRequested',
            RuntimeEventTypeEnum::TurnCancelled->value => 'onTurnCancelled',
            RuntimeEventTypeEnum::RunCancelled->value => 'onRunCancelled',
        ];
    }

    /**
     * Accepted run cancellation drops the execution human-input queue.
     * No cancellation block until the turn/run settles.
     */
    public function onCancellationRequested(TranscriptProjectionEvent $event): void
    {
        $event->state->cancelPendingQuestions($event->runId());
    }

    public function onTurnCancelled(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $reason = (string) ($p['reason'] ?? 'user_cancelled');

        // Canonical step abortion clears the operation, not the human-input
        // queue. Only accepted run cancellation or termination closes questions.
        $state->removeOrphanedToolCallBlocks($event->runId());
        $state->removeActiveStreamingBlocks($event->runId(), retainInterruptedToolResults: true);
        $state->markAssistantMessagesCompleted($event->runId());
        $state->addCancelledBlock($event->runId(), $reason, 'turn');
    }

    public function onRunCancelled(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $reason = (string) ($p['reason'] ?? 'user_cancelled');

        $state->removeOrphanedToolCallBlocks($event->runId());
        $state->removeActiveStreamingBlocks($event->runId(), retainInterruptedToolResults: true);
        $state->markAssistantMessagesCompleted($event->runId());
        $state->cancelPendingQuestions($event->runId());
        $state->addCancelledBlock($event->runId(), $reason, 'run');
    }
}
