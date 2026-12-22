<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime;

use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\CodingAgent\Runtime\Contract\ChildRunTranscriptSnapshotDTO;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Full-stream child run replay projection using its own TranscriptProjector instance.
 *
 * Does not apply retained-history filtering (unlike SessionTranscriptProvider).
 */
final readonly class ChildRunTranscriptSnapshotProvider
{
    public function __construct(
        private EventStoreInterface $eventStore,
        private RuntimeEventMapper $eventMapper,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function snapshot(string $runId): ChildRunTranscriptSnapshotDTO
    {
        $runEvents = $this->eventStore->allFor($runId);

        $replayEvents = [];
        $maxSeq = 0;

        foreach ($runEvents as $runEvent) {
            $runtimeEvent = $this->eventMapper->toRuntimeEvent($runEvent);
            if (null === $runtimeEvent) {
                continue;
            }

            $replayEvents[] = $runtimeEvent;

            if ($runtimeEvent->seq > 0 && $runtimeEvent->seq > $maxSeq) {
                $maxSeq = $runtimeEvent->seq;
            }
        }

        $projector = new TranscriptProjector($this->eventDispatcher);
        foreach ($replayEvents as $runtimeEvent) {
            $projector->accept($runtimeEvent);
        }

        return new ChildRunTranscriptSnapshotDTO(
            $projector->blocks(),
            $replayEvents,
            $maxSeq,
        );
    }
}
