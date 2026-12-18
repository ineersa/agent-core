<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\History;

use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\CodingAgent\Session\RunHistoryIndex;

/**
 * Scalar plan for replaying the history startup recovery selects for one turn
 * anchor, computed from the committed records alone.
 *
 * It follows {@see RunHistoryIndex}: a turn's
 * anchor is the sequence of its turn_advanced record, its predecessor is the
 * anchor selected when it started, and turn numbers may repeat. The anchor's
 * predecessor chain selects records by the anchor each record had when it was
 * written, and commands by the turn that consumed them and by abandoned
 * launches suppressed on selection. Only records through the anchor are
 * observed, so later branches cannot change what an earlier anchor selects.
 */
final readonly class HistoryAnchorReplayPlan
{
    /**
     * @param array<int, true> $prefix           selected anchors
     * @param array<int, int>  $deferredAnchors  seq => anchor, for records written before their turn's first anchor
     * @param array<int, true> $excludedCommands seq of commands suppressed or consumed outside the prefix
     */
    private function __construct(
        private int $anchor,
        private array $prefix,
        private array $deferredAnchors,
        private array $excludedCommands,
    ) {
    }

    /**
     * @param iterable<RunEvent> $events chronological committed events of one run, ending with the anchor's turn_advanced record
     */
    public static function build(iterable $events, int $anchor): self
    {
        $turnAnchors = [];
        $anchors = [];
        $selected = 0;
        $unanchored = [];
        $deferred = [];
        $commands = [];
        $unconsumed = [];
        $lastSeq = null;
        $runId = null;
        foreach ($events as $event) {
            if ((null !== $lastSeq && $event->seq <= $lastSeq) || (null !== $runId && $runId !== $event->runId) || $event->seq > $anchor) {
                throw new \RuntimeException('Anchor replay planning requires chronological unique events from one run through the anchor.');
            }
            $lastSeq = $event->seq;
            $runId = $event->runId;
            $recordAnchor = $event->turnNo > 0 ? self::latest($turnAnchors, $anchors, $event->turnNo, false) : 0;
            if (RunEventTypeEnum::TurnAdvanced->value === $event->type) {
                $turn = (int) ($event->payload['turn_no'] ?? $event->turnNo);
                if ($turn > 0) {
                    $recordAnchor = $event->seq;
                    $anchors[$recordAnchor] = ['turn' => $turn, 'predecessor' => $selected, 'retained' => true, 'completion' => 0];
                    $turnAnchors[$turn][] = $recordAnchor;
                    $selected = $recordAnchor;
                    foreach ($unanchored[$turn] ?? [] as $seq) {
                        $deferred[$seq] = $recordAnchor;
                        if (isset($commands[$seq])) {
                            $commands[$seq]['source'] = $recordAnchor;
                        }
                    }
                    unset($unanchored[$turn]);
                    foreach ($unconsumed as $seq => $unused) {
                        $commands[$seq]['target'] = $recordAnchor;
                    }
                    $unconsumed = [];
                }
            } elseif (RunEventTypeEnum::HistoryPositionSet->value === $event->type) {
                $position = (int) ($event->payload['position_turn_no'] ?? $event->turnNo);
                $candidate = self::latest($turnAnchors, $anchors, $position, true);
                if (0 === $position || $candidate > 0) {
                    $selected = $candidate;
                }
                $completion = $selected > 0 ? $anchors[$selected]['completion'] : 0;
                if ('history_select' === ($event->payload['reason'] ?? null) && $completion > 0) {
                    // Launches after the selected turn completed were abandoned by the selection.
                    foreach ($unconsumed as $seq => $unused) {
                        if ($commands[$seq]['source'] === $selected && $seq > $completion && $seq < $event->seq) {
                            $commands[$seq]['suppressed'] = true;
                            unset($unconsumed[$seq]);
                        }
                    }
                }
            } elseif (RunEventTypeEnum::HistoryTailDiscarded->value === $event->type) {
                $selected = self::latest($turnAnchors, $anchors, (int) ($event->payload['after_turn_no'] ?? 0), true);
                foreach ($anchors as $candidate => $unused) {
                    if ($candidate > $selected) {
                        $anchors[$candidate]['retained'] = false;
                    }
                }
            } elseif (\in_array($event->type, [RunEventTypeEnum::AgentEnd->value, RunEventTypeEnum::LlmStepCompleted->value], true) && $recordAnchor > 0) {
                $anchors[$recordAnchor]['completion'] = $event->seq;
            }
            if ($event->turnNo > 0 && 0 === $recordAnchor) {
                $unanchored[$event->turnNo][] = $event->seq;
            }
            if (self::isCommand($event)) {
                $commands[$event->seq] = ['source' => $recordAnchor, 'target' => null, 'suppressed' => false];
                $unconsumed[$event->seq] = true;
            }
        }
        if ($lastSeq !== $anchor || !isset($anchors[$anchor])) {
            throw new \RuntimeException('Anchor replay planning did not end at the anchor turn record.');
        }

        $prefix = [];
        for ($current = $anchor; $current > 0; $current = $anchors[$current]['predecessor']) {
            $prefix[$current] = true;
        }
        $excluded = [];
        foreach ($commands as $seq => $command) {
            if ($command['suppressed'] || (null !== $command['target'] && !isset($prefix[$command['target']]))) {
                $excluded[$seq] = true;
            }
        }

        return new self($anchor, $prefix, $deferred, $excluded);
    }

    /**
     * Second pass over the same events: yields those the anchor selects.
     *
     * @param iterable<RunEvent> $events
     *
     * @return \Generator<int, RunEvent>
     */
    public function select(iterable $events): \Generator
    {
        $latest = [];
        foreach ($events as $event) {
            if ($event->seq > $this->anchor) {
                throw new \RuntimeException('Anchor replay selection read past its anchor.');
            }
            $anchor = $event->turnNo > 0 ? ($latest[$event->turnNo] ?? 0) : 0;
            if (RunEventTypeEnum::TurnAdvanced->value === $event->type && ($turn = (int) ($event->payload['turn_no'] ?? $event->turnNo)) > 0) {
                $anchor = $latest[$turn] = $event->seq;
            }
            $anchor = 0 === $anchor ? ($this->deferredAnchors[$event->seq] ?? 0) : $anchor;
            // History controls and run-level records are always visible.
            if (0 === $event->turnNo
                || \in_array($event->type, [RunEventTypeEnum::HistoryPositionSet->value, RunEventTypeEnum::HistoryTailDiscarded->value], true)
                || (isset($this->prefix[$anchor]) && !isset($this->excludedCommands[$event->seq]))) {
                yield $event;
            }
        }
    }

    /**
     * @param array<int, list<int>>                                                           $turnAnchors
     * @param array<int, array{turn: int, predecessor: int, retained: bool, completion: int}> $anchors
     */
    private static function latest(array $turnAnchors, array $anchors, int $turn, bool $retained): int
    {
        if ($turn <= 0) {
            return 0;
        }
        for ($index = \count($turnAnchors[$turn] ?? []) - 1; $index >= 0; --$index) {
            $anchor = $turnAnchors[$turn][$index];
            if (!$retained || $anchors[$anchor]['retained']) {
                return $anchor;
            }
        }

        return 0;
    }

    private static function isCommand(RunEvent $event): bool
    {
        return \in_array($event->type, [RunEventTypeEnum::AgentCommandQueued->value, RunEventTypeEnum::AgentCommandApplied->value], true);
    }
}
