<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\ProjectionPipeline;

use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * Projects tool-call and tool-execution events into ToolCall and
 * ToolResult transcript blocks.
 */
final readonly class ToolProjectionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly SubagentProgressDisplayFormatter $subagentProgressFormatter,
        private readonly DenormalizerInterface $denormalizer,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Tool call streaming
            RuntimeEventTypeEnum::ToolCallStarted->value => 'onToolCallStarted',
            RuntimeEventTypeEnum::ToolCallArgumentsDelta->value => 'onToolCallArgumentsDelta',
            RuntimeEventTypeEnum::ToolCallArgumentsCompleted->value => 'onToolCallArgumentsCompleted',
            // Tool execution
            RuntimeEventTypeEnum::ToolExecutionStarted->value => 'onToolExecutionStarted',
            RuntimeEventTypeEnum::ToolExecutionOutputDelta->value => 'onToolExecutionOutputDelta',
            RuntimeEventTypeEnum::ToolCallAcknowledged->value => 'onToolExecutionCompleted',
            RuntimeEventTypeEnum::ToolExecutionCompleted->value => 'onToolExecutionCompleted',
            RuntimeEventTypeEnum::ToolExecutionFailed->value => 'onToolExecutionFailed',
            RuntimeEventTypeEnum::ToolExecutionCancelled->value => 'onToolExecutionCancelled',
            // Orphan cleanup: remove ToolCall blocks whose tool_call_id
            // was never executed (common in parallel LLM responses where
            // the LLM emits multiple non-empty tool calls but the runtime
            // only accepts one).
            RuntimeEventTypeEnum::TurnStarted->value => 'onTurnStarted',
        ];
    }

    // ── Tool call ────────────────────────────────────────────────────────────

    public function onToolCallStarted(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $toolCallId = (string) ($p['tool_call_id'] ?? '');
        $toolName = (string) ($p['tool_name'] ?? '');
        $blockId = 'tool_call_'.$toolCallId;

        $state->addBlock(new TranscriptBlock(
            id: $blockId,
            kind: TranscriptBlockKindEnum::ToolCall,
            runId: $event->runId(),
            seq: $state->nextSeq(),
            text: $toolName,
            meta: [
                'tool_call_id' => $toolCallId,
                'tool_name' => $toolName,
            ],
            streaming: true,
        ));
    }

    public function onToolCallArgumentsDelta(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $toolCallId = (string) ($p['tool_call_id'] ?? '');
        // Stream subscriber emits 'partial_json', not 'delta'.
        $delta = (string) ($p['partial_json'] ?? $p['delta'] ?? '');
        $blockId = 'tool_call_'.$toolCallId;
        $block = $state->getBlock($blockId);

        if (null === $block) {
            return;
        }

        $state->updateBlock($blockId, $block->appendText($delta));
    }

    public function onToolCallArgumentsCompleted(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $toolCallId = (string) ($p['tool_call_id'] ?? '');
        $arguments = $p['arguments'] ?? [];
        $blockId = 'tool_call_'.$toolCallId;
        $block = $state->getBlock($blockId);

        // Suppress tool-call blocks with empty arguments (common in parallel
        // tool-call responses where the LLM emits placeholder calls alongside
        // the single valid one).  If a real tool_execution.started for this
        // id arrives later, it creates its own ToolResult block independently.
        if ([] === $arguments) {
            $state->removeBlock($blockId);

            return;
        }

        $argumentsText = $state->argumentsToText($arguments);

        if (null === $block) {
            // Tool call block was never started — create a completed snapshot.
            $toolName = (string) ($p['tool_name'] ?? '');
            $text = '' !== $toolName ? $toolName.$argumentsText : $argumentsText;

            $state->addBlock(new TranscriptBlock(
                id: $blockId,
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: $event->runId(),
                seq: $state->nextSeq(),
                text: $text,
                meta: [
                    'tool_call_id' => $toolCallId,
                    'tool_name' => $toolName,
                    'arguments' => $arguments,
                ],
                streaming: false,
            ));

            return;
        }

        // Replace the accumulated streaming text (raw JSON deltas) with
        // the canonical formatted arguments.  This avoids displaying
        // duplicated/raw JSON like bash({"cmd":"ls"})(command: "ls").
        $toolName = (string) ($block->meta['tool_name'] ?? $p['tool_name'] ?? '');
        $text = '' !== $toolName ? $toolName.$argumentsText : $argumentsText;
        $meta = $block->meta;
        $meta['arguments'] = $arguments;

        $state->updateBlock($blockId, $block->with(
            text: $text,
            streaming: false,
            meta: $meta,
        ));
    }

    // ── Tool execution ───────────────────────────────────────────────────────

    public function onToolExecutionStarted(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $toolCallId = (string) ($p['tool_call_id'] ?? '');
        $toolName = (string) ($p['tool_name'] ?? '');

        // Direct !shell (and similar non-streamed paths) emit tool_execution.started
        // with arguments but never tool_call.* events. Synthesize a finalized ToolCall
        // once so the exchange card can show command: args. Guard by block id so normal
        // LLM-streamed ToolCall blocks are never duplicated.
        $arguments = $p['arguments'] ?? null;
        if (\is_array($arguments) && [] !== $arguments) {
            $callBlockId = 'tool_call_'.$toolCallId;
            if (null === $state->getBlock($callBlockId)) {
                $argumentsText = $state->argumentsToText($arguments);
                $text = '' !== $toolName ? $toolName.$argumentsText : $argumentsText;
                $state->addBlock(new TranscriptBlock(
                    id: $callBlockId,
                    kind: TranscriptBlockKindEnum::ToolCall,
                    runId: $event->runId(),
                    seq: $state->nextSeq(),
                    text: $text,
                    meta: [
                        'tool_call_id' => $toolCallId,
                        'tool_name' => $toolName,
                        'arguments' => $arguments,
                    ],
                    streaming: false,
                ));
            }
        }

        $blockId = 'tool_result_'.$toolCallId;

        $state->addBlock(new TranscriptBlock(
            id: $blockId,
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: $event->runId(),
            seq: $state->nextSeq(),
            text: 'Running…',
            meta: [
                'tool_call_id' => $toolCallId,
                'tool_name' => $toolName,
                ...isset($p['started_at']) ? ['started_at' => $p['started_at']] : [],
            ],
            streaming: true,
        ));

        // Remove still-streaming phantom ToolCall blocks now that a
        // concrete tool is known to be executing.  This handles the case
        // where the LLM emitted ToolCallStart for a tool that never
        // appeared in ToolCallComplete (e.g. «read...» visible alongside
        // the actual completed «bash(command: ...)»).
        //
        // Only streaming blocks are removed — finalized (non-streaming)
        // blocks that await execution are safe to keep; the full orphan
        // sweep runs at TurnStarted after all tools in the batch have
        // executed or been dropped.
        $state->removePhantomStreamingToolCallBlocks();
    }

    public function onToolExecutionOutputDelta(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $toolCallId = (string) ($p['tool_call_id'] ?? '');
        $delta = (string) ($p['delta'] ?? '');
        $blockId = 'tool_result_'.$toolCallId;
        $block = $state->getBlock($blockId);

        if (null === $block || true === ($block->meta['backgrounded'] ?? false)) {
            return;
        }

        if (\array_key_exists('subagent_progress', $p)) {
            $progress = $this->denormalizeProgress($p['subagent_progress']);
            $meta = $block->meta;
            $meta['subagent_progress'] = $progress;
            if (isset($p['tool_name']) && \is_string($p['tool_name']) && '' !== $p['tool_name']) {
                $meta['tool_name'] = $p['tool_name'];
            }
            $state->updateBlock($blockId, $block->with(
                text: $this->subagentProgressFormatter->format($progress),
                streaming: true,
                meta: $meta,
            ));

            return;
        }

        $state->updateBlock($blockId, $block->appendText($delta));
    }

    public function onToolExecutionCompleted(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $toolCallId = (string) ($p['tool_call_id'] ?? '');
        $result = (string) ($p['result'] ?? '');
        $blockId = 'tool_result_'.$toolCallId;

        $existing = $state->getBlock($blockId);

        // Background acknowledgment already froze this historical card.
        if (true === ($existing?->meta['backgrounded'] ?? false)) {
            return;
        }

        // Empty completion preserves useful progress, but not the Running… placeholder.
        $toolName = (string) ($existing?->meta['tool_name'] ?? $p['tool_name'] ?? '');
        if ('' === $result) {
            $prior = $existing->text ?? '';
            $progress = $existing?->meta['subagent_progress'] ?? null;
            $placeholder = $progress instanceof SubagentProgressSnapshotDTO ? $this->subagentProgressFormatter->format($progress) : 'Running…';
            $result = str_starts_with($prior, $placeholder) ? substr($prior, \strlen($placeholder)) : $prior;
            if ('' === $result) {
                $result = '' !== $toolName ? $toolName.' completed' : 'Completed';
            }
        }
        $meta = [
            'tool_call_id' => $toolCallId,
            'is_error' => false,
            'result' => $result,
            'backgrounded' => true === ($p['backgrounded'] ?? false),
            ...$this->terminalTimingMeta($p, $existing),
        ];
        if (true === ($p['refused'] ?? false)) {
            $meta['refused'] = true;
        }
        if (isset($p['details'])) {
            $meta['details'] = $p['details'];
        }
        if (isset($p['tool_name'])) {
            $meta['tool_name'] = $p['tool_name'];
        }
        if (null !== $existing) {
            if (isset($existing->meta['tool_name'])) {
                $meta['tool_name'] = $existing->meta['tool_name'];
            }
        }
        $progress = $this->finalProgress($p, $existing, 'completed');
        if (null !== $progress) {
            $meta['subagent_progress'] = $progress;
            $meta['subagent_final'] = true;
        }

        $displayText = $result;
        if (null !== $progress) {
            $widgetText = $this->subagentProgressFormatter->format($progress);
            $displayText = $widgetText."\n\n".$result;
        }

        $state->upsertToolResultBlock($blockId, $event->runId(), $displayText, $meta, false);
    }

    public function onToolExecutionFailed(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $toolCallId = (string) ($p['tool_call_id'] ?? '');
        $result = (string) ($p['result'] ?? '');
        $blockId = 'tool_result_'.$toolCallId;

        $existing = $state->getBlock($blockId);
        if (true === ($existing?->meta['backgrounded'] ?? false)) {
            return;
        }
        $meta = [
            'tool_call_id' => $toolCallId,
            'is_error' => true,
            ...$this->terminalTimingMeta($p, $existing),
        ];
        if ('' !== $result) {
            $meta['result'] = $result;
        }
        if (isset($p['details'])) {
            $meta['details'] = $p['details'];
        }
        if (isset($p['tool_name'])) {
            $meta['tool_name'] = $p['tool_name'];
        }
        if (null !== $existing) {
            if (isset($existing->meta['tool_name'])) {
                $meta['tool_name'] = $existing->meta['tool_name'];
            }
        }
        $progress = $this->finalProgress($p, $existing, 'failed');
        if (null !== $progress) {
            $meta['subagent_progress'] = $progress;
            $meta['subagent_final'] = true;
        }

        $displayText = $result;
        if (null !== $progress) {
            $widgetText = $this->subagentProgressFormatter->format($progress);
            $displayText = '' !== $result ? $widgetText."\n\n".$result : $widgetText;
        }

        $state->upsertToolResultBlock($blockId, $event->runId(), $displayText, $meta, false);
    }

    public function onToolExecutionCancelled(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $toolCallId = (string) ($p['tool_call_id'] ?? '');
        $blockId = 'tool_result_'.$toolCallId;
        $timedOut = (bool) ($p['timed_out'] ?? false);

        if (true === ($state->getBlock($blockId)?->meta['backgrounded'] ?? false)) {
            return;
        }

        $meta = [
            ...($state->getBlock($blockId)->meta ?? []),
            'tool_call_id' => $toolCallId,
            'cancelled' => true,
            'timed_out' => $timedOut,
            'is_error' => true,
            ...$this->terminalTimingMeta($p, $state->getBlock($blockId)),
        ];

        if (isset($p['subagent_progress'])) {
            $meta['subagent_progress'] = $this->denormalizeProgress($p['subagent_progress']);
            $meta['subagent_final'] = true;
        }

        $text = $timedOut ? 'Timed out' : 'Cancelled';

        $state->upsertToolResultBlock($blockId, $event->runId(), $text, $meta, false);
    }

    // ── Orphan cleanup ───────────────────────────────────────────────────────

    /**
     * Remove orphaned ToolCall blocks at the start of a new turn.
     *
     * After tool execution completes for a turn, any remaining ToolCall
     * blocks without a matching ToolResult represent calls that the LLM
     * emitted but the runtime never executed (e.g. parallel placeholder
     * calls).  Cleaning them at TurnStarted ensures they are gone before
     * the next turn's content appears.
     */
    public function onTurnStarted(TranscriptProjectionEvent $event): void
    {
        $event->state->removeOrphanedToolCallBlocks();
    }

    /**
     * The snapshot stored with the tool result. Results of sessions written by 0.4.4 and older carry none; their
     * card keeps the last stored progress event.
     *
     * @param array<string, mixed> $payload
     */
    private function finalProgress(array $payload, ?TranscriptBlock $existing, string $status): ?SubagentProgressSnapshotDTO
    {
        if (isset($payload['subagent_progress'])) {
            return $this->denormalizeProgress($payload['subagent_progress']);
        }
        $progress = $existing?->meta['subagent_progress'] ?? null;
        if (!$progress instanceof SubagentProgressSnapshotDTO || true !== ($existing->meta['cancelled'] ?? false)) {
            return $progress;
        }

        return new SubagentProgressSnapshotDTO(...[...get_object_vars($progress), 'status' => $status, 'activeTool' => null]);
    }

    private function denormalizeProgress(mixed $progress): SubagentProgressSnapshotDTO
    {
        if (!\is_array($progress)) {
            throw new \InvalidArgumentException('subagent_progress payload must be an array when present.');
        }

        return $this->denormalizer->denormalize($progress, SubagentProgressSnapshotDTO::class);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function terminalTimingMeta(array $payload, ?TranscriptBlock $existing): array
    {
        $meta = [];
        $start = $existing?->meta['started_at'] ?? null;
        $end = $payload['ended_at'] ?? null;
        if (\is_string($start)) {
            $meta['started_at'] = $start;
        }
        if (\is_string($end)) {
            $meta['ended_at'] = $end;
        }
        if (isset($payload['duration_ms'])) {
            $meta['duration_ms'] = max(0, (int) $payload['duration_ms']);
        } elseif (\is_string($start) && \is_string($end)) {
            $meta['duration_ms'] = max(0, (int) round(
                ((float) new \DateTimeImmutable($end)->format('U.u') - (float) new \DateTimeImmutable($start)->format('U.u')) * 1000,
            ));
        }

        return $meta;
    }
}
