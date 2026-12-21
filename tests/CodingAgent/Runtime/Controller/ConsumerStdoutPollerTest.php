<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller;

use Ineersa\CodingAgent\Runtime\Contract\RuntimeErrorCaptureConfig;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeExceptionBoundary;
use Ineersa\CodingAgent\Runtime\Controller\ConsumerStdoutPoller;
use Ineersa\CodingAgent\Runtime\Controller\ConsumerStdoutSourceInterface;
use Ineersa\CodingAgent\Runtime\Controller\RuntimeEventEmitter;
use Ineersa\CodingAgent\Runtime\Protocol\JsonlCodec;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @covers \Ineersa\CodingAgent\Runtime\Controller\ConsumerStdoutPoller
 */
final class ConsumerStdoutPollerTest extends TestCase
{
    public function testPollsMultipleConsumersAndAccumulatesPartialLines(): void
    {
        $source = new FakeConsumerStdoutSource([
            'llm#0' => '{"v":1,"type":"assistant.text.delta","runId":"r1","seq":0,"payload":{}}'."\n",
            'tool#0' => '{"v":1,"type":"turn.started","runId":"r1","seq":10,"pay',
            'tool#1' => 'not-json noise from messenger'."\n",
        ]);

        $emitter = $this->createEmitter();
        $emitter->openStdout();
        $this->replaceStdoutWithMemory($emitter);

        $poller = new ConsumerStdoutPoller(
            $source,
            $emitter,
            new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(), new NullLogger()),
            $this->createStub(LoggerInterface::class),
        );

        $poller->pollOnce();
        $source->chunks = [
            'tool#0' => 'load":{}}'."\n",
        ];
        $poller->pollOnce();

        $raw = $this->readStdout($emitter);
        $this->assertStringContainsString('assistant.text.delta', $raw);
        $this->assertStringContainsString('turn.started', $raw);
        $this->assertStringNotContainsString('not-json', $raw);
    }

    public function testCoalescesMatchingStreamChunksBeforeCompletionAndControl(): void
    {
        $source = new FakeConsumerStdoutSource([
            'llm#0' => $this->line('assistant.text_delta', ['block_id' => 'text-1', 'text' => 'Hello '])
                .$this->line('assistant.text_delta', ['block_id' => 'text-1', 'text' => 'world'])
                .$this->line('assistant.text_completed', ['block_id' => 'text-1'])
                .$this->line('human_input.requested', ['question_id' => 'q-1']),
        ]);
        $emitter = $this->createEmitter();
        $emitter->openStdout();
        $this->replaceStdoutWithMemory($emitter);
        $poller = new ConsumerStdoutPoller(
            $source,
            $emitter,
            new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(), new NullLogger()),
            $this->createStub(LoggerInterface::class),
        );

        $poller->pollOnce();

        $events = $this->eventsFromStdout($emitter);
        $this->assertSame(['assistant.text_delta', 'assistant.text_completed', 'human_input.requested'], array_map(
            static fn (RuntimeEvent $event): string => $event->type,
            $events,
        ));
        $this->assertSame('Hello world', $events[0]->payload['text']);
    }

    public function testForwardsCanonicalToolProgressInsteadOfDroppingItAsTransientBacklog(): void
    {
        $source = new FakeConsumerStdoutSource([
            'run_control#0' => $this->line('tool_execution.output_delta', [
                'tool_call_id' => 'tc-parallel',
                'subagent_progress' => [
                    'mode' => 'parallel',
                    'status' => 'running',
                    'completed_count' => 1,
                    'total_count' => 2,
                ],
            ]).$this->line('tool_execution.output_delta', [
                'tool_call_id' => 'tc-parallel',
                'subagent_progress' => [
                    'mode' => 'parallel',
                    'status' => 'completed',
                    'completed_count' => 2,
                    'total_count' => 2,
                ],
            ], seq: 53),
        ]);
        $emitter = $this->createEmitter();
        $emitter->openStdout();
        $this->replaceStdoutWithMemory($emitter);
        $poller = new ConsumerStdoutPoller(
            $source,
            $emitter,
            new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(), new NullLogger()),
            $this->createStub(LoggerInterface::class),
        );

        $poller->pollOnce();

        $events = $this->eventsFromStdout($emitter);
        $this->assertCount(2, $events);
        $this->assertSame([0, 53], array_map(
            static fn (RuntimeEvent $event): int => $event->seq,
            $events,
        ));
        $this->assertSame(['running', 'completed'], array_map(
            static fn (RuntimeEvent $event): ?string => $event->payload['subagent_progress']['status'] ?? null,
            $events,
        ));
        $this->assertSame(2, $events[1]->payload['subagent_progress']['completed_count'] ?? null);
    }

    public function testDoesNotReorderDistinctStreamKeysOrRetainFramesBetweenPolls(): void
    {
        $source = new FakeConsumerStdoutSource([
            'llm#0' => $this->line('assistant.text_delta', ['block_id' => 'text-1', 'text' => 'a'])
                .$this->line('assistant.text_delta', ['block_id' => 'text-2', 'text' => 'b'])
                .$this->line('assistant.text_delta', ['block_id' => 'text-1', 'text' => 'c']),
        ]);
        $emitter = $this->createEmitter();
        $emitter->openStdout();
        $this->replaceStdoutWithMemory($emitter);
        $poller = new ConsumerStdoutPoller(
            $source,
            $emitter,
            new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(), new NullLogger()),
            $this->createStub(LoggerInterface::class),
        );

        $poller->pollOnce();
        $source->chunks = [
            'llm#0' => $this->line('assistant.text_delta', ['block_id' => 'text-1', 'text' => 'd']),
        ];
        $poller->pollOnce();

        $events = $this->eventsFromStdout($emitter);
        $this->assertSame(['a', 'b', 'c', 'd'], array_map(
            static fn (RuntimeEvent $event): string => $event->payload['text'],
            $events,
        ));
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('largeEvents')]
    public function testPreservesLargeEventsAcrossPipeSplitsBeyond64KiB(string $type, int $seq, array $payload): void
    {
        $large = $this->line($type, $payload, seq: $seq);
        $this->assertGreaterThan(65_536, \strlen($large));

        $prefix = substr($large, 0, 50_000);
        $middle = substr($large, 50_000, 20_000);
        $suffix = substr($large, 70_000);
        $this->assertSame($large, $prefix.$middle.$suffix);
        $this->assertStringNotContainsString("\n", $prefix.$middle);
        $this->assertGreaterThan(65_536, \strlen($prefix) + \strlen($middle));

        $source = new FakeConsumerStdoutSource([
            'llm#0' => $this->line('turn.started', ['turn' => 1], seq: 11).$prefix,
            'tool#0' => $this->line('tool_execution.started', ['tool_call_id' => 'tc-1'], seq: 1),
        ]);
        $emitter = $this->createEmitter();
        $emitter->openStdout();
        $this->replaceStdoutWithMemory($emitter);
        $poller = new ConsumerStdoutPoller(
            $source,
            $emitter,
            new RuntimeExceptionBoundary(new RuntimeErrorCaptureConfig(), new NullLogger()),
            $this->createStub(LoggerInterface::class),
        );

        $poller->pollOnce();
        $this->assertSame(['turn.started', 'tool_execution.started'], array_map(
            static fn (RuntimeEvent $event): string => $event->type,
            $this->eventsFromStdout($emitter),
        ));

        $source->chunks = [
            'llm#0' => $middle,
            'tool#0' => $this->line('tool_execution.completed', ['tool_call_id' => 'tc-1'], seq: 2),
        ];
        $poller->pollOnce();
        $this->assertSame(
            ['turn.started', 'tool_execution.started', 'tool_execution.completed'],
            array_map(static fn (RuntimeEvent $event): string => $event->type, $this->eventsFromStdout($emitter)),
        );

        $source->chunks = [
            'llm#0' => $suffix.$this->line('turn.completed', ['turn' => 1], seq: 13),
        ];
        $poller->pollOnce();

        $events = $this->eventsFromStdout($emitter);
        $this->assertSame([
            'turn.started',
            'tool_execution.started',
            'tool_execution.completed',
            $type,
            'turn.completed',
        ], array_map(static fn (RuntimeEvent $event): string => $event->type, $events));
        $this->assertSame($seq, $events[3]->seq);
        $this->assertSame($payload, $events[3]->payload);
        $this->assertSame(13, $events[4]->seq);
    }

    /** @return iterable<string, array{string, int, array<string, mixed>}> */
    public static function largeEvents(): iterable
    {
        $text = str_repeat('A', 70_000);
        yield 'canonical assistant message' => ['assistant.message_completed', 12, ['text' => $text]];
        yield 'transient child approval' => ['child_execution.input_observed', 0, [
            'child_run_id' => 'child', 'child_sequence' => 2, 'phase' => 'permission',
            'request_id' => hash('sha256', 'request'), 'tool_name' => 'test_tool', 'arguments' => ['text' => $text],
        ]];
    }

    /** @param array<string, mixed> $payload */
    private function line(string $type, array $payload, int $seq = 0): string
    {
        return JsonlCodec::encodeEvent(new RuntimeEvent($type, 'run-1', $seq, $payload));
    }

    /** @return list<RuntimeEvent> */
    private function eventsFromStdout(RuntimeEventEmitter $emitter): array
    {
        return array_map(
            static fn (string $line): RuntimeEvent => JsonlCodec::decodeEvent($line),
            array_filter(explode("\n", $this->readStdout($emitter))),
        );
    }

    private function createEmitter(): RuntimeEventEmitter
    {
        return new RuntimeEventEmitter(
            logger: $this->createStub(LoggerInterface::class),
        );
    }

    private function replaceStdoutWithMemory(RuntimeEventEmitter $emitter): void
    {
        $ref = new \ReflectionClass($emitter);
        $prop = $ref->getProperty('stdout');
        $memory = fopen('php://memory', 'w+b');
        $this->assertIsResource($memory);
        $prop->setValue($emitter, $memory);
    }

    private function readStdout(RuntimeEventEmitter $emitter): string
    {
        $ref = new \ReflectionClass($emitter);
        $prop = $ref->getProperty('stdout');
        $stdout = $prop->getValue($emitter);
        $this->assertIsResource($stdout);
        rewind($stdout);

        return stream_get_contents($stdout) ?: '';
    }
}

/**
 * @internal
 */
final class FakeConsumerStdoutSource implements ConsumerStdoutSourceInterface
{
    /** @param array<string, string> $chunks */
    public function __construct(public array $chunks)
    {
    }

    public function readIncrementalStdoutByConsumer(): iterable
    {
        foreach ($this->chunks as $key => $chunk) {
            yield $key => $chunk;
        }
        $this->chunks = [];
    }
}
