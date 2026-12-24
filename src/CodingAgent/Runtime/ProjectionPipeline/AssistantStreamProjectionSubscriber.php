<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\ProjectionPipeline;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class AssistantStreamProjectionSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            RuntimeEventTypeEnum::AssistantMessageStarted->value => 'onMessageStarted',
            RuntimeEventTypeEnum::AssistantTextStarted->value => 'onTextStarted',
            RuntimeEventTypeEnum::AssistantTextDelta->value => 'onTextDelta',
            RuntimeEventTypeEnum::AssistantTextCompleted->value => 'onTextCompleted',
            RuntimeEventTypeEnum::AssistantThinkingStarted->value => 'onThinkingStarted',
            RuntimeEventTypeEnum::AssistantThinkingDelta->value => 'onThinkingDelta',
            RuntimeEventTypeEnum::AssistantThinkingCompleted->value => 'onThinkingCompleted',
            RuntimeEventTypeEnum::AssistantMessageCompleted->value => 'onMessageCompleted',
            RuntimeEventTypeEnum::AssistantMessageFailed->value => 'onMessageFailed',
        ];
    }

    /**
     * Retry starts discard native text from the previous attempt, not thinking.
     */
    public function onMessageStarted(TranscriptProjectionEvent $event): void
    {
        $event->state->removeNativeTextBlocksExcept($event->runId(), (string) ($event->payload()['step_id'] ?? ''), []);
    }

    // ── Text block ───────────────────────────────────────────────────────────

    public function onTextStarted(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $blockId = (string) ($p['block_id'] ?? '');

        // Use step_id as message_id so canonical message_completed can
        // find and finalize this streaming block instead of creating a duplicate.
        if (!isset($p['message_id']) && isset($p['step_id'])) {
            $p['message_id'] = (string) $p['step_id'];
        }

        $state->addBlock(new TranscriptBlock(
            id: $blockId,
            kind: TranscriptBlockKindEnum::AssistantMessage,
            runId: $event->runId(),
            seq: $state->nextSeq(),
            text: (string) ($p['text'] ?? ''),
            meta: $state->buildAssistantMeta($p),
            streaming: true,
        ));
    }

    public function onTextDelta(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $blockId = (string) ($p['block_id'] ?? '');
        // The stream observer stores text under the 'text' key,
        // not 'delta' (which is only used in mock-style tests).
        $delta = (string) ($p['text'] ?? '');

        $block = $state->getBlock($blockId);
        if (null === $block || false === $block->streaming) {
            return;
        }

        $state->updateBlock($blockId, $block->appendText($delta));
    }

    public function onTextCompleted(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $blockId = (string) ($p['block_id'] ?? '');

        $block = $state->getBlock($blockId);
        if (null === $block && \array_key_exists('output_index', $p) && '' !== ($p['text'] ?? '')) {
            // Process buffering may retain only the complete native checkpoint.
            $this->onTextStarted($event);
            $block = $state->getBlock($blockId);
        }
        if (null === $block) {
            return;
        }

        if (\array_key_exists('output_index', $p) && '' === ($p['text'] ?? '')) {
            $state->removeBlock($blockId);

            return;
        }
        $meta = $block->meta;
        foreach (['phase', 'item_id', 'output_index'] as $key) {
            if (\array_key_exists($key, $p)) {
                $meta[$key] = $p[$key];
            }
        }
        $state->updateBlock($blockId, $block
            ->with(text: isset($p['text']) ? (string) $p['text'] : $block->text, meta: $meta)
            ->finalize(),
        );
    }

    // ── Thinking block ───────────────────────────────────────────────────────

    public function onThinkingStarted(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $blockId = (string) ($p['block_id'] ?? '');

        // Use step_id as message_id so canonical message_completed can
        // find and finalize this streaming block instead of creating a duplicate.
        if (!isset($p['message_id']) && isset($p['step_id'])) {
            $p['message_id'] = (string) $p['step_id'];
        }

        $existing = $state->getBlock($blockId);
        if (null !== $existing && TranscriptBlockKindEnum::AssistantThinking === $existing->kind) {
            // A model stream may contain several reasoning segments correlated to
            // the same transcript block. Reopen the block without discarding the
            // summary accumulated by earlier segments.
            $state->updateBlock($blockId, $existing->with(streaming: true));

            return;
        }

        $state->addBlock(new TranscriptBlock(
            id: $blockId,
            kind: TranscriptBlockKindEnum::AssistantThinking,
            runId: $event->runId(),
            seq: $state->nextSeq(),
            text: (string) ($p['text'] ?? ''),
            meta: $state->buildAssistantMeta($p),
            streaming: true,
        ));
    }

    public function onThinkingDelta(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $blockId = (string) ($p['block_id'] ?? '');
        // The stream observer stores thinking text under the 'thinking'
        // key (not 'delta' like text deltas).
        $delta = (string) ($p['thinking'] ?? '');

        $block = $state->getBlock($blockId);
        if (null === $block || false === $block->streaming) {
            return;
        }

        $state->updateBlock($blockId, $block->appendText($delta));
    }

    public function onThinkingCompleted(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $blockId = (string) ($p['block_id'] ?? '');

        $block = $state->getBlock($blockId);
        if (null === $block) {
            return;
        }

        // Thinking text arrives under the 'thinking' key from the stream
        // observer, not 'text'.
        $thinkingText = (string) ($p['thinking'] ?? '');
        $state->updateBlock($blockId, $block
            ->with(text: '' !== $thinkingText ? $thinkingText : $block->text)
            ->finalize(),
        );
    }

    // ── Message lifecycle ────────────────────────────────────────────────────

    public function onMessageCompleted(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $messageId = (string) ($p['message_id'] ?? '');

        $event->state->finalizeMessageBlocks($messageId);

        // ── Reconstruct or complete canonical thinking block ──
        //
        // Streaming thinking deltas are not persisted in events.jsonl.
        // On replay the canonical llm_step_completed carries
        // details.thinking with the full thinking text.  Create a
        // non-streaming, not collapsed AssistantThinking block so resume
        // shows the same thinking content the user saw in the live TUI,
        // or update the single live block when compaction dropped unread
        // trailing deltas.
        // (Display collapse is a local rendering policy, not a projection
        // concern — see tui.transcript.thinking.visible.)
        //
        // Thinking is created FIRST so it appears before assistant text
        // and tool-call blocks, matching live projection order.
        $canonicalThinking = (string) ($p['details']['thinking'] ?? '');
        $this->reconcileMessageBlock(
            $event,
            $messageId,
            TranscriptBlockKindEnum::AssistantThinking,
            'think_'.$messageId,
            $canonicalThinking,
        );

        if (isset($p['content'])) {
            $ids = [];
            $textIds = [];
            foreach ($p['content'] as $part) {
                if ('tool_call' === $part['type']) {
                    $id = $this->projectToolCall($event, $part, $messageId);
                    if (null !== $id) {
                        $ids[] = $id;
                    }
                    continue;
                }
                $id = (string) $part['block_id'];
                $textIds[] = $id;
                $text = (string) $part['text'];
                if ('' === $text) {
                    $event->state->removeBlock($id);
                    continue;
                }
                $block = $event->state->getBlock($id);
                $meta = $event->state->buildAssistantMeta(array_replace($p, $part));
                $event->state->addBlock(null !== $block
                    ? $block->with(text: $text, meta: $meta)->finalize()
                    : new TranscriptBlock($id, TranscriptBlockKindEnum::AssistantMessage, $event->runId(), $event->state->nextSeq(), $text, $meta),
                );
                $ids[] = $id;
            }
            $event->state->removeNativeTextBlocksExcept($event->runId(), $messageId, $textIds);
            $event->state->orderMessageContent($ids);
            $event->state->markAssistantMessagesCompleted($event->runId(), $messageId);

            return;
        }

        // ── Reconstruct or complete canonical (non-streaming) text block ──
        //
        // On replay (no streaming deltas in events.jsonl) there are no
        // blocks yet, so create the non-streaming text block from the
        // canonical llm_step_completed text. On the live path, per-run
        // compaction drops unread trailing deltas once message_completed
        // arrives; update the single existing block to the full text.
        //
        // We check specifically for AssistantMessage kind because
        // thinking and tool-call blocks (reconstructed above) also
        // carry the message_id and would cause a false positive.
        $text = (string) ($p['text'] ?? '');
        $this->reconcileMessageBlock(
            $event,
            $messageId,
            TranscriptBlockKindEnum::AssistantMessage,
            'msg_'.$messageId,
            $text,
        );

        // ── Reconstruct canonical tool-call blocks ──
        //
        // Streaming tool-call deltas are not persisted in events.jsonl.
        // On replay the canonical llm_step_completed carries
        // assistant_message.tool_calls with id, name, and arguments.
        // Create non-streaming ToolCall blocks for each call that
        // doesn't already have a block (the live streaming path already
        // created finalized ToolCall blocks during the original session).
        $canonicalToolCalls = $p['tool_calls'] ?? [];
        if (\is_array($canonicalToolCalls) && [] !== $canonicalToolCalls) {
            foreach ($canonicalToolCalls as $tc) {
                if (!\is_array($tc)) {
                    continue;
                }
                $this->projectToolCall($event, $tc, $messageId);
            }
        }

        $event->state->markAssistantMessagesCompleted($event->runId(), $messageId);
    }

    public function onMessageFailed(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $messageId = (string) ($p['message_id'] ?? '');

        $state->finalizeMessageBlocks($messageId);

        $state->addBlock(new TranscriptBlock(
            id: $state->pickErrorBlockId($p, $messageId),
            kind: TranscriptBlockKindEnum::Error,
            runId: $event->runId(),
            seq: $state->nextSeq(),
            text: (string) ($p['text'] ?? 'Assistant message failed'),
            meta: [
                'message_id' => $messageId,
                'stop_reason' => (string) ($p['stop_reason'] ?? 'error'),
            ],
        ));
    }

    /**
     * Reconcile a canonical text or thinking block on message completion without
     * overwriting multi-block messages or repainting unchanged completed blocks.
     */
    private function reconcileMessageBlock(
        TranscriptProjectionEvent $event,
        string $messageId,
        TranscriptBlockKindEnum $kind,
        string $newBlockId,
        string $text,
    ): void {
        if ('' === $text) {
            return;
        }

        $state = $event->state;
        if (!$state->hasBlockOfKindForMessageId($messageId, $kind)) {
            $state->addBlock(new TranscriptBlock(
                id: $newBlockId,
                kind: $kind,
                runId: $event->runId(),
                seq: $state->nextSeq(),
                text: $text,
                meta: $state->buildAssistantMeta($event->payload()),
                streaming: false,
            ));

            return;
        }

        $matches = array_values(array_filter(
            $state->blocks(),
            static fn (TranscriptBlock $block): bool => $block->kind === $kind
                && ($block->meta['message_id'] ?? '') === $messageId,
        ));
        if (1 === \count($matches) && ($matches[0]->text !== $text || $matches[0]->streaming)) {
            $state->updateBlock($matches[0]->id, $matches[0]->with(text: $text)->finalize());
        }
    }

    /** @param array<string, mixed> $call */
    private function projectToolCall(TranscriptProjectionEvent $event, array $call, string $messageId): ?string
    {
        $callId = (string) ($call['id'] ?? '');
        if ('' === $callId) {
            return null;
        }
        $id = 'tool_call_'.$callId;
        if (null === $event->state->getBlock($id)) {
            $name = (string) ($call['name'] ?? '');
            $arguments = $call['arguments'] ?? [];
            $argsText = \is_array($arguments) && [] !== $arguments ? $event->state->argumentsToText($arguments) : '()';
            $event->state->addBlock(new TranscriptBlock(
                id: $id,
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: $event->runId(),
                seq: $event->state->nextSeq(),
                text: $name.$argsText,
                meta: ['tool_call_id' => $callId, 'tool_name' => $name, 'arguments' => $arguments, 'message_id' => $messageId],
            ));
        }

        return $id;
    }
}
