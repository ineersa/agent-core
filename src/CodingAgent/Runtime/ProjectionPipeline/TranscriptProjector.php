<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\ProjectionPipeline;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Public API facade for the transcript projection.
 *
 * Accepts typed {@see RuntimeEvent} instances, wraps them in a
 * {@see TranscriptProjectionEvent}, and dispatches through Symfony's
 * EventDispatcher to family-grouped subscriber classes.
 *
 * Not a shared service: every replay, snapshot and session creates its own
 * projector, so no projection state crosses them.
 */
final readonly class TranscriptProjector
{
    public function __construct(
        private EventDispatcherInterface $eventDispatcher,
        private TranscriptProjectionState $state = new TranscriptProjectionState(),
    ) {
    }

    /**
     * Accept a single runtime event and update the projection.
     *
     * Unknown event types are silently ignored (no subscriber matches).
     */
    public function accept(RuntimeEvent $event): void
    {
        $projEvent = new TranscriptProjectionEvent($event, $this->state);
        $this->eventDispatcher->dispatch($projEvent, $projEvent->type());
    }

    /**
     * Return the current ordered list of transcript blocks.
     *
     * @return list<TranscriptBlock>
     */
    public function blocks(): array
    {
        return $this->state->blocks();
    }

    /**
     * Drain ordinary dirty changes since the previous drain without re-materializing
     * finalized history. Always incremental: live TUI state merges these deltas
     * into an existing snapshot (resume/history-position). Callers that need a full ordered
     * list use {@see blocks()} and build {@see TranscriptChangeSet::full()} themselves.
     */
    public function drainChanges(): TranscriptChangeSet
    {
        return $this->state->drainChanges();
    }

    /**
     * Reset all internal state so a fresh replay produces the same output.
     */
    public function reset(): void
    {
        $this->state->reset();
    }

    public function activeSince(): ?int
    {
        return $this->state->activeSince;
    }

    /**
     * Replace projected transcript blocks without replaying runtime events.
     *
     * Used after history-position wholesale rebuild so the live projector matches
     * the isolated snapshot and subsequent compaction.completed can find prior
     * retention markers. Does not mutate usage/activity; clears dirty tracking.
     *
     * @param list<TranscriptBlock> $blocks
     */
    public function replaceProjectedBlocks(array $blocks, ?int $activeSince = null): void
    {
        $this->state->activeSince = $activeSince;
        $this->state->replaceBlocks($blocks);
    }
}
