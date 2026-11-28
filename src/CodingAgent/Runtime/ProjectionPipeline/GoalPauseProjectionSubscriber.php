<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\ProjectionPipeline;

use Ineersa\CodingAgent\Entity\HatfieldSessionRepository;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/** The notice is local UI text, not a message to the model. */
#[AsEventListener(event: RuntimeEventTypeEnum::RunCompleted->value)]
final readonly class GoalPauseProjectionSubscriber
{
    public function __construct(private HatfieldSessionRepository $sessions)
    {
    }

    public function __invoke(TranscriptProjectionEvent $event): void
    {
        $sequence = $event->runtimeEvent->seq;
        if ($sequence <= 0 || ($this->sessions->goalState($event->runId())['paused_at'] ?? null) !== $sequence) {
            return;
        }
        $seq = $event->state->nextSeq();
        $event->state->addBlock(new TranscriptBlock(
            id: 'goal_paused_'.$seq,
            kind: TranscriptBlockKindEnum::System,
            runId: $event->runId(),
            seq: $seq,
            text: 'Session goal paused after three automatic continuations without work beyond reading the goal. Use /goal resume to continue.',
        ));
    }
}
