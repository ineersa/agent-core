<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Session\Replay;

use Ineersa\AgentCore\Application\Replay\RunStateReducer;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressDeliveryService;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireCallable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/** One indexed body traversal feeds execution and optional display reducers. */
final readonly class SessionReplayCoordinator
{
    private const int VIEW_BYTES = 4 * 1024 * 1024;
    private const int VIEW_BLOCKS = 2000;

    public function __construct(
        private RunHistorySourceProviderInterface $eventStore,
        private RunStateReducer $reducer,
        private RuntimeEventMapper $mapper,
        private EventDispatcherInterface $eventDispatcher,
        private LoggerInterface $logger,
        private CommandStoreInterface $commands,
        #[AutowireCallable(service: DeferredSubagentBatchProgressDeliveryService::class, method: 'snapshotOfCall')] private \Closure $subagentSnapshot,
    ) {
    }

    public function reconstruct(RunState $existing, ?int $positionTurnNo = null, bool $withTranscript = false): ?SessionReplayResultDTO
    {
        $source = $this->eventStore->historySource($existing->runId);
        $cut = $source->log->historyCut($source->path, $existing->runId, $positionTurnNo);
        if (null === $cut) {
            return null;
        }
        $projector = new TranscriptProjector($this->eventDispatcher);
        $resume = $withTranscript ? new SessionResumeMetadataProjection() : null;
        $events = $source->log->selectedEvents($source->path, $existing->runId, $cut['sequence'], $cut['anchor']);
        if ($withTranscript) {
            $events = $this->projectAlongside($projector, $events, $resume, $cut['sequence']);
        }
        $state = $this->reducer->replay($existing, $events)->with(['lastSeq' => $cut['sequence']]);
        if (null !== $positionTurnNo) {
            // Historical conversation is not a grant to resume archived work.
            // The committed history_select marker preserves this fence on cold recovery.
            $state = $state->with([
                'turnNo' => $positionTurnNo,
                'status' => RunStatus::Queued === $state->status ? RunStatus::Queued : RunStatus::Completed,
                'currentOperation' => null,
                'currentToolCalls' => [],
                'pendingToolCalls' => [],
                'pendingShellToolCalls' => [],
                'pendingHumanInputRequests' => [],
            ]);
        }

        $result = new SessionReplayResultDTO($state, $withTranscript ? $projector->blocks() : [], $cut['end_offset'], $cut['anchor'], $resume?->toArray() ?? []);
        $this->logger->debug('session_replay.reconstructed', [
            'run_id' => $state->runId, 'session_id' => $state->runId,
            'component' => 'session_replay', 'event_type' => 'session_replay.reconstructed',
            'canonical_sequence' => $state->lastSeq, 'end_offset' => $result->endOffset,
            'selected_anchor' => $result->anchor, 'with_transcript' => $withTranscript,
        ]);

        return $result;
    }

    /** Warm attach projects history without reconstructing or replacing the owner's state. */
    public function display(RunState $current): SessionReplayResultDTO
    {
        $source = $this->eventStore->historySource($current->runId);
        $cut = $source->log->historyCut($source->path, $current->runId);
        if (null === $cut || $current->lastSeq !== $cut['sequence']) {
            throw new \RuntimeException('Warm bootstrap requires the current canonical owner state.');
        }
        $projector = new TranscriptProjector($this->eventDispatcher);
        $resume = new SessionResumeMetadataProjection();
        foreach ($this->projectAlongside($projector, $source->log->selectedEvents($source->path, $current->runId, $cut['sequence'], $cut['anchor']), $resume, $cut['sequence']) as $event) {
            unset($event);
        }

        return new SessionReplayResultDTO($current, $projector->blocks(), $cut['end_offset'], $cut['anchor'], $resume->toArray());
    }

    /**
     * Explicit display-only history read, with no execution-state reconstruction.
     *
     * @param int|null $positionTurnNo Turn to read the display at; null reads the current history
     *
     * @return list<TranscriptBlock>
     */
    public function transcriptAtPosition(string $runId, ?int $positionTurnNo): array
    {
        $source = $this->eventStore->historySource($runId);
        $cut = $source->log->historyCut($source->path, $runId, $positionTurnNo);
        if (null === $cut) {
            return [];
        }
        $projector = new TranscriptProjector($this->eventDispatcher);
        foreach ($this->projectAlongside($projector, $source->log->selectedEvents($source->path, $runId, $cut['sequence'], $cut['anchor']), null, $cut['sequence']) as $event) {
            unset($event);
        }

        return $projector->blocks();
    }

    /** @param list<TranscriptBlock> $blocks
     * @return list<TranscriptBlock> */
    public function extendDisplay(array $blocks, RunEvent $committed, SessionResumeMetadataProjection $resume): array
    {
        $projector = new TranscriptProjector($this->eventDispatcher);
        $projector->replaceProjectedBlocks($blocks, $resume->activeSince);
        foreach ($this->projectAlongside($projector, [$committed], $resume, $committed->seq) as $event) {
            unset($event);
        }

        return $projector->blocks();
    }

    /** @param iterable<RunEvent> $events
     * @return \Generator<int, RunEvent>
     */
    private function projectAlongside(TranscriptProjector $projector, iterable $events, ?SessionResumeMetadataProjection $resume, int $sequence): \Generator
    {
        $sizes = [];
        $positions = null;
        foreach ($events as $event) {
            // A selection can retain run_started but exclude the discarded turn's agent_end.
            // History controls are intentionally absent from the runtime stream.
            if (RunEventTypeEnum::HistoryPositionSet->value === $event->type && 'history_select' === ($event->payload['reason'] ?? null)) {
                $projector->replaceProjectedBlocks($projector->blocks());
                if (null !== $resume) {
                    $resume->activeSince = null;
                }
            }
            $runtime = $this->mapper->toRuntimeEvent($event);
            if (RuntimeEventTypeEnum::ToolExecutionCancelled->value === $runtime?->type && !isset($runtime->payload['subagent_progress'])) {
                // Live progress is not stored, so the card of a subagent needs the state of its child.
                $progress = ($this->subagentSnapshot)($event->runId, $runtime->payload['tool_call_id']);
                if (null !== $progress) {
                    $runtime = new RuntimeEvent($runtime->type, $runtime->runId, $runtime->seq, ['subagent_progress' => $progress] + $runtime->payload);
                }
            }
            if (null === $positions && 'user.message_queued' === $runtime?->type) {
                $positions = [];
                if (null !== $resume) {
                    // This runs within the existing owner-coordinated replay. Keep
                    // only current identities, never all historical queued text.
                    $keys = $this->commands->pendingKeys($event->runId);
                    if ([] !== $keys) {
                        $source = $this->eventStore->historySource($event->runId);
                        $positions = $source->log->latestCommandSequences($source->path, $event->runId, $keys, $sequence);
                    }
                }
            }
            // Completed mailbox rows are deleted. Consult current pending evidence
            // before retaining text, rather than accumulating historical queues.
            $pending = 'user.message_queued' === $runtime?->type
                && $event->seq === ($positions[(string) ($runtime->payload['idempotency_key'] ?? '')] ?? null);
            $resume?->observe($event, $runtime, $pending);
            if (null !== $runtime) {
                $projector->accept($runtime);
                if (null !== $resume) {
                    $resume->activeSince = $projector->activeSince();
                }
                $projector->drainChanges();
                $this->boundView($projector, $sizes);
            }
            unset($runtime);
            yield $event;
            unset($event);
        }
    }

    /** @param array<string, array{reference: \WeakReference<TranscriptBlock>, bytes: int}> $sizes Bounded display-only accounting without owning old blocks. */
    private function boundView(TranscriptProjector $projector, array &$sizes): void
    {
        $blocks = $projector->blocks();
        $bytes = 2 + max(0, \count($blocks) - 1);
        $current = [];
        foreach ($blocks as $block) {
            $size = ($sizes[$block->id]['reference'] ?? null)?->get() === $block ? $sizes[$block->id]['bytes'] : \strlen(json_encode($block, \JSON_THROW_ON_ERROR));
            $current[$block->id] = ['reference' => \WeakReference::create($block), 'bytes' => $size];
            $bytes += $size;
        }
        $sizes = $current;
        while ($bytes > self::VIEW_BYTES || \count($blocks) > self::VIEW_BLOCKS) {
            $boundary = null;
            foreach ($blocks as $index => $block) {
                $previous = $blocks[$index - 1] ?? null;
                $endsExchange = null !== $previous && \in_array($previous->kind, [TranscriptBlockKindEnum::ToolResult, TranscriptBlockKindEnum::Question], true);
                if ($index > 0 && (TranscriptBlockKindEnum::UserMessage === $block->kind || $endsExchange) && $this->isClosedPrefix($blocks, $index)) {
                    $boundary = $index;
                    break;
                }
            }
            if (null === $boundary) {
                throw new \LengthException('Transcript display group exceeds the bootstrap view budget.');
            }
            foreach (\array_slice($blocks, 0, $boundary) as $block) {
                $bytes -= $sizes[$block->id]['bytes'] + 1;
                unset($sizes[$block->id]);
            }
            $blocks = \array_slice($blocks, $boundary);
            $projector->replaceProjectedBlocks($blocks, $projector->activeSince());
        }
    }

    /** @param list<TranscriptBlock> $blocks */
    private function isClosedPrefix(array $blocks, int $boundary): bool
    {
        $calls = [];
        foreach (\array_slice($blocks, 0, $boundary) as $block) {
            $id = $block->meta['tool_call_id'] ?? $block->id;
            if (TranscriptBlockKindEnum::ToolCall === $block->kind) {
                $calls[$id] = true;
            } elseif (TranscriptBlockKindEnum::ToolResult === $block->kind) {
                if ($block->streaming) {
                    return false;
                }
                unset($calls[$id]);
            } elseif ($block->streaming || (TranscriptBlockKindEnum::Question === $block->kind
                && !\in_array($block->meta['status'] ?? null, ['answered', 'cancelled'], true))) {
                return false;
            }
        }

        return [] === $calls;
    }
}
