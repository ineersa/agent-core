<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Stream;

use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Runtime\Stream\AssistantThinkingStreamSubscriber;
use Ineersa\CodingAgent\Runtime\Stream\LlmStreamDispatchObserver;
use Ineersa\CodingAgent\Tests\Support\RecordingRuntimeEventSink;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ThinkingStart;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class AssistantThinkingStreamSubscriberTest extends TestCase
{
    public function testImplicitStartsRetryAndTerminalCleanupStayInvocationLocal(): void
    {
        $sink = new RecordingRuntimeEventSink();
        $subscriber = new AssistantThinkingStreamSubscriber($sink, true);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($subscriber);
        $observer = new LlmStreamDispatchObserver($dispatcher);
        $observer->onStreamStart('run', 'a', 'provider/model', 'high');
        $observer->onStreamStart('run', 'b', 'provider/model', 'high');
        $observer->onDelta('run', 'a', new ThinkingDelta('A'));
        $observer->onDelta('run', 'b', new ThinkingDelta('B'));
        $events = iterator_to_array($sink->drain('run'));
        $this->assertCount(4, $events);
        $this->assertSame(RuntimeEventTypeEnum::AssistantThinkingStarted->value, $events[0]->type);
        $this->assertSame('run_a_thinking', $events[0]->payload['block_id']);
        $this->assertSame(RuntimeEventTypeEnum::AssistantThinkingStarted->value, $events[2]->type);
        $this->assertSame('run_b_thinking', $events[2]->payload['block_id']);
        $observer->onStreamStart('run', 'a', 'provider/model', 'high');
        $observer->onDelta('run', 'b', new ThinkingDelta('B2'));
        $events = iterator_to_array($sink->drain('run'));
        $this->assertCount(1, $events);
        $this->assertSame(RuntimeEventTypeEnum::AssistantThinkingDelta->value, $events[0]->type);
        $observer->onStreamEnd('run', 'a');
        $observer->onDelta('run', 'b', new ThinkingDelta('B3'));
        $events = iterator_to_array($sink->drain('run'));
        $this->assertCount(1, $events);
        $this->assertSame('B3', $events[0]->payload['thinking']);
        $observer->onStreamError('run', 'b', new \RuntimeException('cancelled'));
        $this->assertSame([], (new \ReflectionProperty($subscriber, 'started'))->getValue($subscriber));
    }

    public function testExplicitStartAndCompletionKeepSequentialPayloadSemantics(): void
    {
        $sink = new RecordingRuntimeEventSink();
        $subscriber = new AssistantThinkingStreamSubscriber($sink, true);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($subscriber);
        $observer = new LlmStreamDispatchObserver($dispatcher);
        $observer->onStreamStart('run', null, 'provider/model', 'high');
        $observer->onDelta('run', null, new ThinkingStart());
        $observer->onDelta('run', null, new ThinkingDelta('reason'));
        $observer->onDelta('run', null, new ThinkingComplete('reason', 'signature'));
        $observer->onStreamEnd('run', null);
        $events = iterator_to_array($sink->drain('run'));
        $this->assertCount(3, $events);
        $this->assertSame(RuntimeEventTypeEnum::AssistantThinkingStarted->value, $events[0]->type);
        $this->assertSame(RuntimeEventTypeEnum::AssistantThinkingCompleted->value, $events[2]->type);
        $this->assertSame(['thinking' => 'reason', 'signature' => 'signature', 'block_id' => 'run_thinking'], $events[2]->payload);
        $this->assertSame([], (new \ReflectionProperty($subscriber, 'started'))->getValue($subscriber));
    }

    public function testACompletionLetsTheNextDeltaStartAnotherSegmentOfTheSameStream(): void
    {
        $sink = new RecordingRuntimeEventSink();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new AssistantThinkingStreamSubscriber($sink, true));
        $observer = new LlmStreamDispatchObserver($dispatcher);
        // A model may reason again after a tool call: the second segment follows the first completion.
        $observer->onDelta('run', 'step', new ThinkingDelta('First plan.'));
        $observer->onDelta('run', 'step', new ThinkingComplete('First plan.'));
        $observer->onDelta('run', 'step', new ThinkingDelta('Second look.'));
        $observer->onDelta('run', 'step', new ThinkingComplete('First plan.Second look.'));

        $events = iterator_to_array($sink->drain('run'));
        $this->assertSame([
            RuntimeEventTypeEnum::AssistantThinkingStarted->value,
            RuntimeEventTypeEnum::AssistantThinkingDelta->value,
            RuntimeEventTypeEnum::AssistantThinkingCompleted->value,
            RuntimeEventTypeEnum::AssistantThinkingStarted->value,
            RuntimeEventTypeEnum::AssistantThinkingDelta->value,
            RuntimeEventTypeEnum::AssistantThinkingCompleted->value,
        ], array_column($events, 'type'));
        // The later segment reopens the same block instead of being dropped as deltas of a completed one.
        $this->assertSame($events[0]->payload, $events[3]->payload);
        $this->assertSame(['First plan.', 'Second look.'], array_column(array_column([$events[1], $events[4]], 'payload'), 'thinking'));
    }
}
