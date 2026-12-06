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
use Ineersa\Tui\Transcript\TranscriptVisualProjector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Tui\Render\Renderer;

final class TranscriptActivityGroupWidgetTest extends TestCase
{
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

    /** @return array{TranscriptBlock, TranscriptBlock} */
    private static function exchange(string $id, int $start, ?int $duration): array
    {
        $meta = ['tool_call_id' => $id, 'tool_name' => 'bash'];
        $timing = ['started_at' => \sprintf('2026-12-06T12:00:%02d+00:00', $start)];
        $terminal = null === $duration ? [] : ['duration_ms' => $duration, 'is_error' => false];

        return [
            new TranscriptBlock($id, TranscriptBlockKindEnum::ToolCall, 'run', 1, 'bash', [...$meta, 'arguments' => ['command' => 'echo '.$id]]),
            new TranscriptBlock($id.'-result', TranscriptBlockKindEnum::ToolResult, 'run', 2, 'result', [...$meta, ...$timing, ...$terminal], streaming: null === $duration),
        ];
    }
}
