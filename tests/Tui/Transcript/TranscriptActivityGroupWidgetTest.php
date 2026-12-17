<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Transcript;

use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Config\TuiTranscriptThinkingConfig;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\TranscriptActivityGroupWidget;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use Ineersa\Tui\Transcript\TranscriptVisualNode;
use Ineersa\Tui\Transcript\TranscriptVisualProjector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Tui\Render\Renderer;

final class TranscriptActivityGroupWidgetTest extends TestCase
{
    private const string CLOCK = '2026-12-06T12:00:38+00:00';

    public function testOverlappingCallsUseElapsedWallTimeAndTick(): void
    {
        $previous = Clock::get();
        $clock = new MockClock('2026-12-06T12:00:06+00:00');
        Clock::set($clock);
        try {
            [$first, $firstResult] = self::exchange('first', 0, 4000);
            [$second, $secondResult] = self::exchange('second', 2, null);
            $widget = $this->widget([$first, $second, $firstResult, $secondResult]);
            $this->assertStringContainsString('◐ 2 tool calls · 6s', $this->render($widget));
            $clock->modify('+2 seconds');
            // Deliver the same scheduled callback directly, without waiting on the loop clock.
            new \ReflectionMethod($widget, 'onScheduledTick')->invoke($widget);
            $this->assertStringContainsString('◓ 2 tool calls · 8s', $this->render($widget));
            [, $terminal] = self::exchange('second', 2, 5000);
            $done = $this->widget([$first, $second, $firstResult, $terminal]);
            $this->assertStringContainsString('● 2 tool calls · 7s', $this->render($done));
        } finally {
            Clock::set($previous);
        }
    }

    public function testSequentialCallsIncludeTheGapAndDeduplicateResultBeforeCall(): void
    {
        [$first, $firstResult] = self::exchange('first', 0, 2000);
        [$second, $secondResult] = self::exchange('second', 5, 3000);
        $text = $this->render($this->widget([$firstResult, $first, $second, $secondResult]));
        $this->assertStringContainsString('● 2 tool calls · 8s', $text);
        $this->assertStringContainsString('⎿ bash ×2', $text);
        $this->assertStringNotContainsString('3 tool calls', $text);
    }

    public function testSingleCallKeepsDurationBeforeLongArgumentsAndUsesPairedCall(): void
    {
        [$call, $result] = self::exchange('long', 0, 3000);
        $call = $call->with(meta: [...$call->meta, 'arguments' => ['command' => 'echo '.str_repeat('long', 60)]]);
        $widget = $this->widget([$result, $call]);
        $this->assertStringContainsString('● bash · 3s  $ echo', $this->render($widget, 28));
        $this->assertStringContainsString('● bash · 3s · '.new \DateTimeImmutable('@1796558400')->setTimezone(\IntlTimeZone::createDefault()->toDateTimeZone())->format('Y-m-d H:i:s').'  $ echo', $this->render($widget, 54));
    }

    public function testHiddenThinkingUsesCommonRunningAndDoneHeader(): void
    {
        $config = new TuiTranscriptConfig(thinking: new TuiTranscriptThinkingConfig(visible: false));
        $block = new TranscriptBlock('thinking', TranscriptBlockKindEnum::AssistantThinking, 'run', 1, 'hidden reasoning', streaming: true);
        $this->assertSame('◐ Thinking', trim($this->render($this->widget([$block], $config))));
        $done = $block->with(streaming: false, meta: ['duration_ms' => 1500]);
        $this->assertSame('● Thinking · 1s', trim($this->render($this->widget([$done], $config))));
    }

    public function testSingleSkillReadKeepsDiscoveredAnnotation(): void
    {
        $meta = ['tool_call_id' => 'skill', 'tool_name' => 'read', 'skill_name' => 'testing', 'arguments' => ['path' => 'SKILL.md']];
        $call = new TranscriptBlock('skill', TranscriptBlockKindEnum::ToolCall, 'run', 1, 'read', $meta);
        $this->assertStringContainsString('◐ [skill] testing', $this->render($this->widget([$call])));
    }

    public function testStreamingThinkingAfterFinishedCallsShowsThinkingLineAndSummary(): void
    {
        $previous = Clock::get();
        Clock::set(new MockClock(self::CLOCK));
        try {
            $finished = [...self::exchange('read-a', 0, 10000, 'read', ['path' => 'a.txt']), ...self::exchange('read-b', 10, 10000, 'read', ['path' => 'b.txt']), ...self::exchange('bash', 20, 18000, 'bash', ['command' => 'ls'])];
            $thinking = self::thinking();
            $widget = $this->widget([$thinking, ...$finished]);
            $this->assertSame(['  ◐ 3 tool calls · 38s', '    ⎿ Thinking…', '    ⎿ read ×2, bash ×1'], $this->lines($widget));
            $this->assertStringNotContainsString('private reasoning', $this->render($widget));

            // The same mounted widget is rebound once the thinking stops: the line leaves with the done form.
            $widget->apply($this->group([$thinking->with(streaming: false), ...$finished]));
            $this->assertSame(['  ● 3 tool calls · 38s', '    ⎿ read ×2, bash ×1'], $this->lines($widget));
        } finally {
            Clock::set($previous);
        }
    }

    public function testRunningCallShowsTogetherWithThinkingLineAndSummary(): void
    {
        $previous = Clock::get();
        Clock::set(new MockClock(self::CLOCK));
        try {
            [$bash, $bashResult] = self::exchange('bash', 26, null, 'bash', ['command' => 'sleep 30']);
            $blocks = [self::thinking(), ...self::exchange('read-a', 0, 10000, 'read', ['path' => 'a.txt']), ...self::exchange('read-b', 5, 10000, 'read', ['path' => 'b.txt']), $bash, $bashResult];
            $this->assertSame(['  ◐ 3 tool calls · 38s', '    ⎿ bash  $ sleep 30', '    ⎿ Thinking…', '    ⎿ read ×2, bash ×1'], $this->lines($this->widget($blocks)));
        } finally {
            Clock::set($previous);
        }
    }

    public function testRunningGroupStaysBoundedWithFiveParallelCallsAndThinking(): void
    {
        $previous = Clock::get();
        Clock::set(new MockClock('2026-12-06T12:00:05+00:00'));
        try {
            $blocks = [self::thinking()];
            foreach (range(1, 5) as $i) {
                $blocks = [...$blocks, ...self::exchange("run-$i", 0, null, 'bash', ['command' => "echo run-$i"])];
            }
            // Header, three running lines, overflow count, thinking line, summary: nothing else fits.
            $this->assertSame([
                '  ◐ 5 tool calls · 5s',
                '    ⎿ bash  $ echo run-1',
                '    ⎿ bash  $ echo run-2',
                '    ⎿ bash  $ echo run-3',
                '    +2 more',
                '    ⎿ Thinking…',
                '    ⎿ bash ×5',
            ], $this->lines($this->widget($blocks)));
        } finally {
            Clock::set($previous);
        }
    }

    public function testCallStillStreamingArgumentsIsMarkedPreparingUntilExecutionStarts(): void
    {
        $previous = Clock::get();
        Clock::set(new MockClock(self::CLOCK));
        try {
            $preparing = new TranscriptBlock('write', TranscriptBlockKindEnum::ToolCall, 'run', 1, 'write', ['tool_call_id' => 'write', 'tool_name' => 'write'], streaming: true);
            [$bash, $bashResult] = self::exchange('bash', 0, 2000);
            $this->assertSame(['  ◐ 2 tool calls', '    ⎿ write (preparing…)', '    ⎿ bash ×1, write ×1'], $this->lines($this->widget([$bash, $bashResult, $preparing])));
            // A single call is its own header; it has no start time yet, so no timer.
            $this->assertSame(['  ◐ write (preparing…)'], $this->lines($this->widget([$preparing])));

            // Arguments complete and execution starts: the plain compact line returns, with its timer.
            $started = $preparing->with(streaming: false, meta: [...$preparing->meta, 'arguments' => ['path' => 'out.txt', 'content' => 'x']]);
            [, $writeResult] = self::exchange('write', 33, null, 'write');
            $single = $this->render($this->widget([$started, $writeResult]));
            $this->assertStringStartsWith('  ◐ write', $single);
            $this->assertStringContainsString(' · 5s', $single);
            $this->assertStringNotContainsString('preparing', $single);
            $this->assertStringNotContainsString('⎿', $single);
        } finally {
            Clock::set($previous);
        }
    }

    public function testCappedNoticeFoldsIntoTheSummaryOncePerCall(): void
    {
        $blocks = [...self::exchange('big', 0, 44, 'read', ['path' => 'b.txt']), self::capNotice('big'), ...self::exchange('list', 0, 3000, 'bash', ['command' => 'ls']), self::capNotice('big')];
        $this->assertSame(['  ● 2 tool calls · 3s', '    ⎿ read ×1 (1 capped), bash ×1'], $this->lines($this->widget($blocks)));
        $this->assertStringNotContainsString('Output capped', $this->render($this->widget($blocks)));
    }

    public function testSingleCappedCallIsMarkedOnItsOwnLine(): void
    {
        $blocks = [...self::exchange('big', 0, 44, 'read', ['path' => 'b.txt']), self::capNotice('big')];
        $this->assertSame(['  ● read (capped) · 44ms  path: b.txt'], $this->lines($this->widget($blocks)));
    }

    public function testCappedKindLeadsTheSummarySoItsMarkerSurvivesTruncation(): void
    {
        $blocks = [
            ...self::exchange('search', 0, 900, 'websearch_search', ['query' => 'x']),
            ...self::exchange('open', 1, 100, 'websearch_open', ['id' => '7']),
            ...self::exchange('big', 2, 2000, 'read', ['path' => 'b.txt']),
            self::capNotice('big'),
        ];
        $widget = $this->widget($blocks);
        $this->assertSame(['  ● 3 tool calls · 4s', '    ⎿ read ×1 (1 capped), websearch_search ×1, websearch_open ×1'], $this->lines($widget));

        // A narrow terminal cuts the tail of the one summary line, never the marker.
        $narrow = $this->lines($widget, 44);
        $this->assertCount(2, $narrow);
        $this->assertStringStartsWith('    ⎿ read ×1 (1 capped)', $narrow[1]);
    }

    /** @param list<TranscriptBlock> $blocks */
    private function group(array $blocks, TuiTranscriptConfig $config = new TuiTranscriptConfig()): TranscriptVisualNode
    {
        $projector = new TranscriptVisualProjector($config, new TranscriptDisplayState(compactGroups: true));

        return $projector->replaceAll($blocks)->nodes[0];
    }

    /** @param list<TranscriptBlock> $blocks */
    private function widget(array $blocks, TuiTranscriptConfig $config = new TuiTranscriptConfig()): TranscriptActivityGroupWidget
    {
        $projector = new TranscriptVisualProjector($config, new TranscriptDisplayState(compactGroups: true));
        $widget = new TranscriptActivityGroupWidget($projector->factory(), new DefaultTheme(new ThemePalette('test', [])));
        $widget->apply($projector->replaceAll($blocks)->nodes[0]);

        return $widget;
    }

    private function render(TranscriptActivityGroupWidget $widget, int $width = 80): string
    {
        return implode("\n", new Renderer()->renderFrame($widget, $width, 24)->toArray());
    }

    /** @return list<string> */
    private function lines(TranscriptActivityGroupWidget $widget, int $width = 80): array
    {
        return array_values(array_filter(array_map('rtrim', (new Renderer())->renderFrame($widget, $width, 24)->toArray()), static fn (string $line): bool => '' !== $line));
    }

    private static function thinking(): TranscriptBlock
    {
        return new TranscriptBlock('thinking', TranscriptBlockKindEnum::AssistantThinking, 'run', 1, 'private reasoning', streaming: true);
    }

    /** The System block ModelNotificationProjectionSubscriber emits for a capped tool result. */
    private static function capNotice(string $callId): TranscriptBlock
    {
        return new TranscriptBlock('model_notification_cap-'.$callId, TranscriptBlockKindEnum::System, 'run', 9, "[Output capped: 26964 chars (~6741 tokens) > 20000-char cap]\nSaved full output: /tmp/cap-$callId.txt", [
            'source' => 'output_cap',
            'kind' => 'output_capped',
            'severity' => 'warning',
            'notification_id' => 'cap-'.$callId,
            'tool_call_id' => $callId,
            'producer_metadata' => ['saved_path' => '/tmp/cap-'.$callId.'.txt'],
        ]);
    }

    /**
     * @param array<string, string>|null $arguments
     *
     * @return array{TranscriptBlock, TranscriptBlock}
     */
    private static function exchange(string $id, int $start, ?int $duration, string $tool = 'bash', ?array $arguments = null): array
    {
        $meta = ['tool_call_id' => $id, 'tool_name' => $tool];
        $timing = ['started_at' => \sprintf('2026-12-06T12:00:%02d+00:00', $start)];
        $terminal = null === $duration ? [] : ['duration_ms' => $duration, 'is_error' => false];

        return [
            new TranscriptBlock($id, TranscriptBlockKindEnum::ToolCall, 'run', 1, $tool, [...$meta, 'arguments' => $arguments ?? ['command' => 'echo '.$id]]),
            new TranscriptBlock($id.'-result', TranscriptBlockKindEnum::ToolResult, 'run', 2, 'result', [...$meta, ...$timing, ...$terminal], streaming: null === $duration),
        ];
    }
}
