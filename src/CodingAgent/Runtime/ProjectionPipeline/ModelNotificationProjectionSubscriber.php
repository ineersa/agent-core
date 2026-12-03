<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\ProjectionPipeline;

use Ineersa\AgentCore\Domain\Notification\ModelNotificationDTO;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * Projects generic model_notification events into System transcript blocks.
 *
 * Every canonical model_notification occurrence is rendered as its own
 * System block carrying the exact notification text that the model
 * received. Structured metadata (source, kind, severity, tool_call_id, …)
 * is preserved in the block's meta so downstream renderers can apply
 * severity-based styling (icon, theme color) without text parsing or
 * output-cap-specific checks. Content-stable notification ids alone do
 * not collapse distinct events.
 */
final readonly class ModelNotificationProjectionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private DenormalizerInterface $denormalizer,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            RuntimeEventTypeEnum::ModelNotification->value => 'onModelNotification',
        ];
    }

    public function onModelNotification(TranscriptProjectionEvent $event): void
    {
        /** @var ModelNotificationDTO $notification */
        $notification = $this->denormalizer->denormalize($event->payload(), ModelNotificationDTO::class);
        $state = $event->state;
        $blockSeq = $state->nextSeq();
        $eventSeq = $event->runtimeEvent->seq;
        // Notification DTO ids are content-stable (for example late output-cap
        // reuses one id while each canonical model_notification event gets a
        // new seq and saved path). Key the transcript block by event seq so
        // every occurrence stays visible in chronological order. Positive-seq
        // replay of the same event still replaces in place.
        $blockId = $eventSeq > 0
            ? \sprintf('model_notification_%s_%d', $notification->id, $eventSeq)
            : \sprintf('model_notification_%s_t%d', $notification->id, $blockSeq);

        // Build metadata for downstream renderers.
        $meta = [
            'source' => $notification->source,
            'kind' => $notification->kind,
            'severity' => $notification->severity,
            'notification_id' => $notification->id,
        ];

        // Generic notifications only attach tool_call_id when present; tool_result_replace always has it.
        if (null !== $notification->toolCallId) {
            $meta['tool_call_id'] = $notification->toolCallId;
        }

        // Carry through any extra producer metadata.
        if ([] !== $notification->metadata) {
            $meta['producer_metadata'] = $notification->metadata;
        }

        $state->addBlock(new TranscriptBlock(
            id: $blockId,
            kind: TranscriptBlockKindEnum::System,
            runId: $event->runId(),
            seq: $blockSeq,
            text: $notification->text,
            meta: $meta,
            streaming: false,
        ));

        // When a notification replaces the tool-result text in the model
        // context (delivery=tool_result_replace), compact the related
        // ToolResult block so the TUI does not show raw/full output that
        // the model never saw.  The exact model-facing notification is
        // already visible in the System block above.
        // DTO invariant requires nonblank toolCallId for this delivery.
        if ('tool_result_replace' === $notification->delivery) {
            /** @var non-empty-string $toolCallId */
            $toolCallId = $notification->toolCallId;
            $this->compactCappedToolResult(
                $state,
                $event->runId(),
                $toolCallId,
                $notification->toolName,
            );
        }
    }

    /**
     * Compact a ToolResult block whose raw output was replaced by a
     * notification.  The visible text becomes a generic status label
     * like 'read completed' — the exact model-facing notification is
     * shown in the System block.
     *
     * Preserves existing ToolResult metadata (tool_name, is_error, etc.)
     * since upsertToolResultBlock replaces metadata entirely rather than
     * merging.
     */
    private function compactCappedToolResult(
        TranscriptProjectionState $state,
        string $runId,
        string $toolCallId,
        ?string $toolName,
    ): void {
        $toolResultBlockId = 'tool_result_'.$toolCallId;
        $existing = $state->getBlock($toolResultBlockId);

        // If no ToolResult block exists yet (e.g. notification arrived
        // before tool_execution.completed via late hook), do nothing —
        // the primary ToolProjectionSubscriber will create it later.
        if (null === $existing) {
            return;
        }

        // Prefer tool_name from the notification payload, then from
        // existing ToolResult block metadata, then nothing.
        $resolvedName = $toolName
            ?? (\is_string($existing->meta['tool_name'] ?? null) && '' !== $existing->meta['tool_name']
                ? $existing->meta['tool_name']
                : null);

        $isError = \is_bool($existing->meta['is_error'] ?? null)
            && $existing->meta['is_error'];

        $label = null !== $resolvedName
            ? $resolvedName.($isError ? ' failed' : ' completed')
            : ($isError ? 'failed' : 'completed');

        // The compact notification keeps correlation and status, not the
        // full result text or its display details.
        $meta = $existing->meta;
        unset($meta['details'], $meta['result']);
        $meta['compact_label'] = true;
        $meta['tool_call_id'] = $toolCallId;

        $state->upsertToolResultBlock(
            blockId: $toolResultBlockId,
            runId: $runId,
            text: $label,
            meta: $meta,
            streaming: false,
        );
    }
}
