<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Stream;

use Ineersa\CodingAgent\Runtime\Contract\RuntimeEventSinkInterface;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingStart;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Maps thinking streaming deltas (ThinkingStart, ThinkingDelta,
 * ThinkingComplete) to assistant thinking transient events.
 *
 * ThinkingStart → assistant.thinking_started.
 * ThinkingDelta → assistant.thinking_delta (with implicit start if needed).
 * ThinkingComplete → assistant.thinking_completed.
 * ThinkingSignature → silently skipped.
 * Resets per-stream state on llm_stream.start and after each ThinkingComplete: one stream
 * may hold several reasoning segments, as when a model reasons again after a tool call.
 *
 * Events are emitted both to the runtime event sink (in-process) and
 * the StdoutRuntimeEventSink (cross-process via LLM consumer stdout pipe
 * in async mode).
 *
 * @internal
 */
final class AssistantThinkingStreamSubscriber implements EventSubscriberInterface
{
    /** @var array<string, true> */
    private array $started = [];

    /**
     * @param RuntimeEventSinkInterface  $sink       in-process sink (always available)
     * @param ?RuntimeEventSinkInterface $stdoutSink STDOUT pipe sink for LLM consumer (nullable:
     *                                               in in-process/test mode there is no STDOUT pipe; the sink auto-detects TTY and returns early)
     */
    public function __construct(
        private readonly RuntimeEventSinkInterface $sink,
        private readonly ?RuntimeEventSinkInterface $stdoutSink = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LlmStreamDispatchObserver::EVENT_START => 'onStreamStart',
            LlmStreamDispatchObserver::EVENT_END => 'onStreamStart',
            LlmStreamDispatchObserver::EVENT_ERROR => 'onStreamStart',
            ThinkingStart::class => 'onThinkingStart',
            ThinkingDelta::class => 'onThinkingDelta',
            ThinkingComplete::class => 'onThinkingComplete',
        ];
    }

    public function onStreamStart(RuntimeStreamLifecycleEvent $event): void
    {
        unset($this->started[$this->streamKey($event->runId, $event->stepId)]);
    }

    public function onThinkingStart(RuntimeStreamDeltaEvent $event): void
    {
        if ($event->handled) {
            return;
        }

        $this->started[$this->streamKey($event->runId, $event->stepId)] = true;
        $event->handled = true;

        $this->emit(
            $event->runId, $event->stepId,
            RuntimeEventTypeEnum::AssistantThinkingStarted,
            [],
            $this->blockId($event->runId, $event->stepId, 'thinking'),
        );
    }

    public function onThinkingDelta(RuntimeStreamDeltaEvent $event): void
    {
        if ($event->handled) {
            return;
        }

        $delta = $event->delta;
        \assert($delta instanceof ThinkingDelta);
        $event->handled = true;

        if (!isset($this->started[$this->streamKey($event->runId, $event->stepId)])) {
            $this->started[$this->streamKey($event->runId, $event->stepId)] = true;

            $this->emit(
                $event->runId, $event->stepId,
                RuntimeEventTypeEnum::AssistantThinkingStarted,
                [],
                $this->blockId($event->runId, $event->stepId, 'thinking'),
            );
        }

        $this->emit(
            $event->runId, $event->stepId,
            RuntimeEventTypeEnum::AssistantThinkingDelta,
            ['thinking' => $delta->getThinking()],
            $this->blockId($event->runId, $event->stepId, 'thinking'),
        );
    }

    public function onThinkingComplete(RuntimeStreamDeltaEvent $event): void
    {
        if ($event->handled) {
            return;
        }

        $delta = $event->delta;
        \assert($delta instanceof ThinkingComplete);
        $event->handled = true;

        // Only a new start reopens the completed block for the deltas of a later
        // reasoning segment of the same stream; without it they would be dropped.
        unset($this->started[$this->streamKey($event->runId, $event->stepId)]);

        $this->emit(
            $event->runId, $event->stepId,
            RuntimeEventTypeEnum::AssistantThinkingCompleted,
            [
                'thinking' => $delta->getThinking(),
                'signature' => $delta->getSignature(),
            ],
            $this->blockId($event->runId, $event->stepId, 'thinking'),
        );
    }

    private function streamKey(string $runId, ?string $stepId): string
    {
        return json_encode([$runId, $stepId], \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function emit(
        string $runId,
        ?string $stepId,
        RuntimeEventTypeEnum $type,
        array $payload = [],
        ?string $blockId = null,
    ): void {
        $merged = $payload;

        if (null !== $stepId) {
            $merged['step_id'] = $stepId;
        }

        if (null !== $blockId) {
            $merged['block_id'] = $blockId;
        }

        $event = new RuntimeEvent(
            type: $type->value,
            runId: $runId,
            seq: 0,
            payload: $merged,
        );

        if ($this->stdoutSink instanceof StdoutRuntimeEventSink && $this->stdoutSink->isPipe()) {
            $this->stdoutSink->emit($event);

            return;
        }

        $this->sink->emit($event);
    }

    private function blockId(string $runId, ?string $stepId, string $kind): string
    {
        if (null !== $stepId) {
            return \sprintf('%s_%s_%s', $runId, $stepId, $kind);
        }

        return \sprintf('%s_%s', $runId, $kind);
    }
}
