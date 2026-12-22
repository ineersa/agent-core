<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\ProjectionPipeline;

use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Projects human-input events, approvals included, into Question transcript
 * blocks and marks the answered ones.
 */
final readonly class HitlProjectionSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            RuntimeEventTypeEnum::HumanInputRequested->value => 'onHumanInputRequested',
            RuntimeEventTypeEnum::HumanInputAnswered->value => 'onHumanInputAnswered',
        ];
    }

    public function onHumanInputRequested(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $questionId = (string) ($p['question_id'] ?? '');
        $prompt = (string) ($p['prompt'] ?? '');
        // ui_kind carries the UI semantics (text/confirm/choice/approval);
        // kind is a transport marker (interrupt) from the tool layer.
        // Prefer ui_kind when available.
        $kind = (string) ($p['ui_kind'] ?? $p['kind'] ?? 'question');
        $blockId = 'hitl_'.$questionId;

        $meta = [
            'question_id' => $questionId,
            'kind' => $kind,
            'prompt' => $prompt,
            'status' => 'pending',
        ];
        if (isset($p['request_id'])) {
            $meta['request_id'] = $p['request_id'];
        }
        if (isset($p['schema'])) {
            $meta['schema'] = $p['schema'];
        }
        if (isset($p['tool_call_id'])) {
            $meta['tool_call_id'] = $p['tool_call_id'];
        }
        if (isset($p['tool_name'])) {
            $meta['tool_name'] = $p['tool_name'];
        }

        $state->addBlock(new TranscriptBlock(
            id: $blockId,
            kind: TranscriptBlockKindEnum::Question,
            runId: $event->runId(),
            seq: $state->nextSeq(),
            text: $prompt,
            meta: $meta,
            streaming: false,
        ));
    }

    public function onHumanInputAnswered(TranscriptProjectionEvent $event): void
    {
        $p = $event->payload();
        $state = $event->state;
        $questionId = (string) ($p['question_id'] ?? '');
        $blockId = 'hitl_'.$questionId;
        $block = $state->getBlock($blockId);

        if (null === $block) {
            return;
        }

        $kind = \is_string($block->meta['kind'] ?? null) ? $block->meta['kind'] : '';
        $answer = $this->formatHumanInputAnswerForTranscript($p['answer'] ?? null, $kind);

        $meta = $block->meta;
        $meta['status'] = 'answered';
        $meta['answer'] = $answer;

        $state->updateBlock($blockId, $block->with(
            text: $block->text.('' !== $answer ? " → {$answer}" : ' → (answered)'),
            meta: $meta,
        ));
    }

    /**
     * Normalize human answers for transcript meta/text (confirm booleans → yes/no).
     */
    private function formatHumanInputAnswerForTranscript(mixed $answer, string $kind): string
    {
        if ('confirm' === $kind || 'approval' === $kind) {
            if (\is_bool($answer)) {
                return $answer ? 'yes' : 'no';
            }
            if (\is_string($answer)) {
                $lower = strtolower($answer);
                if ('yes' === $lower || 'true' === $lower || '1' === $lower) {
                    return 'yes';
                }
                if ('no' === $lower || 'false' === $lower || '0' === $lower) {
                    return 'no';
                }
            }
        }

        if (\is_bool($answer)) {
            return $answer ? 'true' : 'false';
        }
        if (\is_scalar($answer)) {
            return (string) $answer;
        }

        return '';
    }
}
