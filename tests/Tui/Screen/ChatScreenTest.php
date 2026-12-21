<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Screen;

use Ineersa\CodingAgent\Runtime\Contract\LoadedResourceItemDTO;
use Ineersa\CodingAgent\Runtime\Contract\LoadedResourceSectionDTO;
use Ineersa\CodingAgent\Runtime\Contract\LoadedResourcesSummaryDTO;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\AssistantStreamProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\CancellationProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\RunLifecycleProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ToolProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\Tui\Application\SessionTui;
use Ineersa\Tui\CompactHeader\CompactHeaderSnapshot;
use Ineersa\Tui\Completion\CompletionState;
use Ineersa\Tui\Completion\CompletionSuggestion;
use Ineersa\Tui\Editor\PromptEditor;
use Ineersa\Tui\Footer\FooterDataProvider;
use Ineersa\Tui\Listener\CompletionMenu;
use Ineersa\Tui\Question\QuestionOverlayWidget;
use Ineersa\Tui\Screen\ChatScreen;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Theme\TuiTheme;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use Ineersa\Tui\Transcript\TranscriptMountedWidget;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\MarkdownWidget;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * Tests for ChatScreen overlay management.
 *
 * Uses a real Symfony TUI with a mocked terminal so we can mount
 * widgets and inspect the widget tree without a real terminal.
 */
class ChatScreenTest extends TestCase
{
    private Tui $tui;
    private ChatScreen $screen;

    protected function setUp(): void
    {
        parent::setUp();

        $dispatcher = new EventDispatcher();
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getEventDispatcher')->willReturn($dispatcher);
        $terminal->method('getColumns')->willReturn(120);
        $terminal->method('getRows')->willReturn(40);
        $terminal->method('isKittyProtocolActive')->willReturn(false);
        $terminal->method('isVirtual')->willReturn(true);

        $this->tui = new Tui(terminal: $terminal, eventDispatcher: $dispatcher);

        $theme = new readonly class implements TuiTheme {
            public function color(ThemeColorEnum $color, string $text): string
            {
                return $text;
            }

            public function muted(string $text): string
            {
                return $text;
            }

            public function success(string $text): string
            {
                return $text;
            }

            public function warning(string $text): string
            {
                return $text;
            }

            public function error(string $text): string
            {
                return $text;
            }

            public function getPalette(): ThemePalette
            {
                return new ThemePalette(
                    name: 'test',
                    colors: [],
                );
            }
        };

        $this->screen = new ChatScreen(
            theme: $theme,
            sessionId: 'test-session',
            promptEditor: new PromptEditor());
    }

    public function testClosedToolGroupPrecedesProgressivelyCommittedAssistantText(): void
    {
        $output = new VirtualTerminal(columns: 100, rows: 30);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(100);
        $terminal->method('getRows')->willReturn(30);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('write')->willReturnCallback($output->write(...));
        $tui = new SessionTui(terminal: $terminal, committedRegions: true);
        $screen = new ChatScreen(new DefaultTheme(new ThemePalette('test', [])), 'split', new PromptEditor(), displayState: new TranscriptDisplayState(compactGroups: true));
        $screen->mount($tui);
        $buffer = new ScreenBuffer(width: 100, height: 30);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new AssistantStreamProjectionSubscriber());
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $apply = static function (string $type, array $payload) use ($projector, $screen, $tui, $output, $buffer): string {
            $projector->accept(new RuntimeEvent($type, 'split', 0, $payload));
            $screen->applyTranscriptChangeSet($projector->drainChanges());
            $tui->requestRender();
            $tui->processRender();
            $delta = $output->consumeOutput();
            $buffer->write($delta);

            return $delta;
        };
        $meta = ['tool_call_id' => 'call', 'tool_name' => 'bash'];
        $apply('tool_call.arguments_completed', [...$meta, 'arguments' => ['command' => 'echo COMPACT_TOOL']]);
        $apply('tool_execution.started', $meta);
        $apply('tool_execution.completed', [...$meta, 'result' => 'output']);
        $this->assertStringContainsString('● bash  $ echo COMPACT_TOOL', $buffer->getScreen());
        $this->assertStringNotContainsString('COMPACT_TOOL', implode("\n", $buffer->getScrollback()));

        $apply('assistant.text_started', ['block_id' => 'answer']);
        $delta = $apply('assistant.text_delta', ['block_id' => 'answer', 'text' => "FIRST_CHUNK\n\n".str_repeat("Middle paragraph\n\n", 35).'LIVE_TAIL']);
        $this->assertStringNotContainsString("\x1b[2J", $delta);
        $scrollback = implode("\n", $buffer->getScrollback());
        $this->assertMatchesRegularExpression('/COMPACT_TOOL.*FIRST_CHUNK/s', $scrollback);
        $this->assertSame(1, substr_count($scrollback, 'COMPACT_TOOL'));
        $this->assertSame(1, substr_count($scrollback, 'FIRST_CHUNK'));
        $this->assertStringNotContainsString('LIVE_TAIL', $scrollback);
        $this->assertStringContainsString('LIVE_TAIL', $buffer->getScreen());
        $this->assertTrue(array_column($projector->blocks(), null, 'id')['answer']->streaming);
    }

    #[TestWith(['identical'])]
    #[TestWith(['changed'])]
    #[TestWith(['shortened'])]
    #[TestWith(['removed'])]
    public function testProgressiveMarkdownScrollback(string $completion): void
    {
        $output = new VirtualTerminal(columns: 100, rows: 30);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(100);
        $terminal->method('getRows')->willReturn(30);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('write')->willReturnCallback($output->write(...));
        $terminal->method('showCursor')->willReturnCallback($output->showCursor(...));
        $terminal->method('hideCursor')->willReturnCallback($output->hideCursor(...));
        $tui = new SessionTui(terminal: $terminal, committedRegions: true);
        $screen = new ChatScreen(new DefaultTheme(new ThemePalette('test', [])), 'split', new PromptEditor());
        $screen->mount($tui);
        $buffer = new ScreenBuffer(width: 100, height: 30);
        $render = static function () use ($tui, $output, $buffer): string {
            $tui->requestRender();
            $tui->processRender();
            $delta = $output->consumeOutput();
            $buffer->write($delta);

            return $delta;
        };
        $history = new TranscriptBlock('history', TranscriptBlockKindEnum::System, 'split', 1, 'RETAINED_HISTORY');
        $live = new TranscriptBlock('live', TranscriptBlockKindEnum::AssistantMessage, 'split', 2, 'ROW_001', streaming: true);
        $screen->setTranscriptBlocks([$history, $live]);
        $render();
        for ($i = 2; $i <= 50; ++$i) {
            $live = $live->with(text: $live->text."\n\n".\sprintf('ROW_%03d', $i));
            $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$live]));
            $delta = $render();
            $this->assertStringNotContainsString("\x1b[2J", $delta);
            $this->assertStringNotContainsString("\x1b[3J", $delta);
            $all = implode("\n", $buffer->getScrollback())."\n".$buffer->getScreen();
            preg_match_all('/ROW_\d{3}/', $all, $matches);
            $this->assertSame(array_map(static fn (int $n): string => \sprintf('ROW_%03d', $n), range(1, $i)), $matches[0]);
        }
        $this->assertStringContainsString('ROW_001', implode("\n", $buffer->getScrollback()));
        if ('removed' === $completion) {
            $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([], ['live']));
        } else {
            $text = match ($completion) {
                'shortened' => 'CANONICAL_SHORT',
                'changed' => str_replace('ROW_001', 'EDIT001', $live->text),
                default => $live->text,
            };
            $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$live->with(text: $text, streaming: false, meta: [TranscriptProjectionState::MESSAGE_COMPLETED_META_KEY => true])]));
        }
        $delta = $render();
        $replays = \in_array($completion, ['removed', 'shortened'], true) ? 1 : 0;
        $this->assertSame($replays, substr_count($delta, "\x1b[2J"));
        $this->assertSame($replays, substr_count($delta, "\x1b[3J"));
        $all = implode("\n", $buffer->getScrollback())."\n".$buffer->getScreen();
        $this->assertSame(1, substr_count($all, 'RETAINED_HISTORY'));
        if ($replays > 0) {
            $this->assertStringNotContainsString('ROW_', $all);
            $this->assertSame('shortened' === $completion ? 1 : 0, substr_count($all, 'CANONICAL_SHORT'));
        } else {
            $this->assertStringNotContainsString('ROW_001', $delta);
            $this->assertStringNotContainsString('EDIT001', $delta);
            preg_match_all('/ROW_\d{3}/', $all, $matches);
            $this->assertSame(array_map(static fn (int $n): string => \sprintf('ROW_%03d', $n), range(1, 50)), $matches[0]);
        }
    }

    #[TestWith(['cancellation'])]
    #[TestWith(['references'])]
    public function testProgressiveChunksSurviveLateDefinitionsButNotCancellation(string $case): void
    {
        $output = new VirtualTerminal(columns: 100, rows: 30);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(100);
        $terminal->method('getRows')->willReturn(30);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('write')->willReturnCallback($output->write(...));
        $terminal->method('showCursor')->willReturnCallback($output->showCursor(...));
        $terminal->method('hideCursor')->willReturnCallback($output->hideCursor(...));
        $tui = new SessionTui(terminal: $terminal, committedRegions: true);
        $screen = new ChatScreen(new DefaultTheme(new ThemePalette('test', [])), 'split', new PromptEditor());
        $screen->mount($tui);
        $buffer = new ScreenBuffer(width: 100, height: 30);
        $render = static function () use ($tui, $output, $buffer): string {
            $tui->requestRender();
            $tui->processRender();
            $delta = $output->consumeOutput();
            $buffer->write($delta);

            return $delta;
        };
        $label = str_repeat('K', 500);
        $text = 'cancellation' === $case
            ? "REMOVED_ASSISTANT\n\n```\n".str_repeat("live code\n", 40)
            : str_repeat('[x]['.$label.'] ', 30)."\n\nLive\n";
        $live = new TranscriptBlock('live', TranscriptBlockKindEnum::AssistantMessage, 'split', 1, $text, streaming: true);
        $screen->setTranscriptBlocks([$live]);
        $render();
        $before = $buffer->getScrollback();
        $this->assertNotEmpty($before);
        if ('cancellation' === $case) {
            // The real projection batches removal with a final cancellation row.
            $cancelled = new TranscriptBlock('cancel', TranscriptBlockKindEnum::Cancelled, 'split', 2, 'turn cancelled');
            $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$cancelled], ['live']));
            $delta = $render();
            $this->assertSame(1, substr_count($delta, "\x1b[2J"));
            $this->assertSame(1, substr_count($delta, "\x1b[3J"));
            $all = implode("\n", $buffer->getScrollback())."\n".$buffer->getScreen();
            $this->assertStringNotContainsString('REMOVED_ASSISTANT', $all);
            $this->assertStringNotContainsString('live code', $all);
            $this->assertSame(1, substr_count($all, 'turn cancelled'));
        } else {
            $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$live->with(text: $text."\n\n[".$label."]: /\n\nNext\n\nTail")]));
            $delta = $render();
            $this->assertStringNotContainsString("\x1b[2J", $delta);
            $this->assertStringNotContainsString("\x1b[3J", $delta);
            $this->assertSame($before, \array_slice($buffer->getScrollback(), 0, \count($before)));
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCommittedFramesAndOverlaysPreservePhysicalScrollback(bool $emptyFirst): void
    {
        $output = new VirtualTerminal(columns: 100, rows: 30);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(100);
        $terminal->method('getRows')->willReturn(30);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('write')->willReturnCallback($output->write(...));
        $terminal->method('showCursor')->willReturnCallback($output->showCursor(...));
        $terminal->method('hideCursor')->willReturnCallback($output->hideCursor(...));
        $tui = new SessionTui(terminal: $terminal, committedRegions: true);
        $theme = new DefaultTheme(new ThemePalette('test', []));
        $screen = new ChatScreen($theme, 'split', new PromptEditor());
        $screen->mount($tui);
        $buffer = new ScreenBuffer(width: 100, height: 30);
        $render = static function () use ($tui, $output, $buffer): string {
            $tui->requestRender();
            $tui->processRender();
            $delta = $output->consumeOutput();
            $buffer->write($delta);

            return $delta;
        };
        if ($emptyFirst) {
            $render();
            $emptyHistory = $buffer->getScrollback();
            $emptyScreen = $buffer->getScreen();
            $popup = new TextWidget(implode("\n", array_fill(0, 15, 'EMPTY_SESSION_POPUP')));
            $screen->insertOverlayAfterEditor($popup);
            $this->assertStringNotContainsString("\x1b[2J", $render());
            $this->assertStringContainsString('EMPTY_SESSION_POPUP', $buffer->getScreen());
            $this->assertSame($emptyHistory, $buffer->getScrollback());
            $screen->removeOverlay($popup);
            $render();
            $this->assertSame($emptyHistory, $buffer->getScrollback());
            // The popup grows the owned region; unused rows stay above the bottom-anchored live content.
            $this->assertSame(ltrim($emptyScreen, "\n"), ltrim($buffer->getScreen(), "\n"));
        }
        $history = new TranscriptBlock('history', TranscriptBlockKindEnum::System, 'split', 1, implode("\n", array_map(static fn (int $i): string => \sprintf('HISTORY_%03d', $i), range(1, 70))));
        $live = new TranscriptBlock('live', TranscriptBlockKindEnum::AssistantMessage, 'split', 2, 'Live', streaming: true);
        $screen->setTranscriptBlocks([$history, $live]);
        $screen->setLoadedResourcesSummary(new LoadedResourcesSummaryDTO([new LoadedResourceSectionDTO('Themes', [new LoadedResourceItemDTO('default')])]));
        $firstFrame = $render();
        $this->assertStringNotContainsString("\x1b[2J", $firstFrame, 'Pre-paint resources are not a change to committed chrome.');
        $this->assertStringNotContainsString("\x1b[3J", $firstFrame);
        $scrollback = $buffer->getScrollback();
        for ($i = 0; $i < 10; ++$i) {
            $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$live->with(text: 'Live '.$i)]));
            $delta = $render();
            $this->assertStringNotContainsString("\x1b[2J", $delta);
            $this->assertStringNotContainsString("\x1b[3J", $delta);
            $this->assertSame($scrollback, $buffer->getScrollback());
        }

        $baselineScreen = $buffer->getScreen();
        foreach ([true, false] as $beforeEditor) {
            $overlay = new TextWidget("POPUP_ROW_1\nPOPUP_ROW_2\nPOPUP_ROW_3");
            if ($beforeEditor) {
                $screen->insertOverlayBeforeEditor($overlay);
            } else {
                $screen->insertOverlayAfterEditor($overlay);
            }
            $render();
            $this->assertStringContainsString('POPUP_ROW_1', $buffer->getScreen());
            $this->assertSame($scrollback, $buffer->getScrollback());
            $screen->removeOverlay($overlay);
            $render();
            $this->assertSame($scrollback, $buffer->getScrollback());
            $this->assertSame($baselineScreen, $buffer->getScreen());
        }
        $completion = new CompletionMenu($theme);
        $state = new CompletionState();
        $state->open([new CompletionSuggestion('COMPLETION_ROW', 'insert', '', 0, 0)]);
        $completion->open($screen, $state, $terminal);
        $render();
        $this->assertStringContainsString('COMPLETION_ROW', $buffer->getScreen());
        $this->assertSame($scrollback, $buffer->getScrollback());
        $completion->close($screen);
        $render();
        $this->assertSame($baselineScreen, $buffer->getScreen());

        $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$live->with(text: 'FINAL_ANSWER', streaming: false, meta: [TranscriptProjectionState::MESSAGE_COMPLETED_META_KEY => true])]));
        $this->assertStringNotContainsString("\x1b[2J", $render());
        $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([new TranscriptBlock('next', TranscriptBlockKindEnum::System, 'split', 3, implode("\n", array_fill(0, 35, 'NEXT_TURN')))]));
        $render();
        $all = implode("\n", $buffer->getScrollback())."\n".$buffer->getScreen();
        for ($i = 1; $i <= 70; ++$i) {
            $this->assertSame(1, substr_count($all, \sprintf('HISTORY_%03d', $i)));
        }
        $this->assertSame(1, substr_count($all, 'FINAL_ANSWER'));

        $screen->setExtensionWarning('fixture', 'late warning');
        $this->assertSame(1, substr_count($render(), "\x1b[2J"));
        $screen->setExtensionWarning('fixture', 'late warning');
        $this->assertStringNotContainsString("\x1b[2J", $render());
        $summary = new LoadedResourcesSummaryDTO([new LoadedResourceSectionDTO('Agents', [new LoadedResourceItemDTO('scout')])]);
        $screen->setLoadedResourcesSummary($summary);
        $this->assertSame(1, substr_count($render(), "\x1b[2J"));
        $screen->setLoadedResourcesSummary($summary);
        $this->assertStringNotContainsString("\x1b[2J", $render());
        $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$history->with(text: 'REPLACED_HISTORY')]));
        $this->assertSame(1, substr_count($render(), "\x1b[2J"));
        $this->assertStringContainsString('REPLACED_HISTORY', implode("\n", $buffer->getScrollback())."\n".$buffer->getScreen());
        $screen->setTranscriptBlocks([]);
        $this->assertSame(1, substr_count($render(), "\x1b[2J"));
        $screen->setTranscriptBlocks([new TranscriptBlock('fresh', TranscriptBlockKindEnum::System, 'split', 4, 'FRESH_AFTER_CLEAR')]);
        $render();
        $this->assertStringContainsString('FRESH_AFTER_CLEAR', $buffer->getScreen());
    }

    public function testCompactGroupStaysLiveOn24RowsThenCommitsAndReplaysOnce(): void
    {
        $output = new VirtualTerminal(columns: 100, rows: 24);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(100);
        $terminal->method('getRows')->willReturn(24);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('write')->willReturnCallback($output->write(...));
        $tui = new SessionTui(terminal: $terminal, committedRegions: true);
        $state = new TranscriptDisplayState(compactGroups: true);
        $screen = new ChatScreen(new DefaultTheme(new ThemePalette('test', [])), 'split', new PromptEditor(), displayState: $state);
        $screen->mount($tui);
        $buffer = new ScreenBuffer(width: 100, height: 24);
        $render = static function () use ($tui, $output, $buffer): string {
            $tui->requestRender();
            $tui->processRender();
            $delta = $output->consumeOutput();
            $buffer->write($delta);

            return $delta;
        };
        $history = new TranscriptBlock('history', TranscriptBlockKindEnum::System, 'split', 1, str_repeat("history\n", 40));
        $calls = $results = [];
        foreach (range(1, 3) as $i) {
            $meta = ['tool_name' => 'bash', 'tool_call_id' => 'parallel-'.$i, 'arguments' => ['command' => 'echo parallel-'.$i]];
            $calls[] = new TranscriptBlock('call-'.$i, TranscriptBlockKindEnum::ToolCall, 'split', $i + 1, 'bash', $meta);
            $results[] = new TranscriptBlock('result-'.$i, TranscriptBlockKindEnum::ToolResult, 'split', $i + 4, 'output-'.$i, [...$meta, 'result' => 'output-'.$i, 'is_error' => false]);
        }
        $screen->setTranscriptBlocks([$history, ...$calls]);
        $render();
        foreach (range(1, 3) as $i) {
            $this->assertStringContainsString('    ⎿ bash  $ echo parallel-'.$i, $buffer->getScreen());
        }
        $this->assertStringContainsString('  ◐ 3 tool calls', $buffer->getScreen());
        $openScrollback = $buffer->getScrollback();
        $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental($results));
        $this->assertStringNotContainsString("\x1b[2J", $render());
        $this->assertSame($openScrollback, $buffer->getScrollback());
        $this->assertStringContainsString("  ● 3 tool calls\n    ⎿ bash ×3", $buffer->getScreen());

        $boundary = new TranscriptBlock('next', TranscriptBlockKindEnum::System, 'split', 8, "BOUNDARY\n".str_repeat("next\n", 40));
        $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$boundary]));
        $this->assertStringNotContainsString("\x1b[2J", $render());
        $committed = implode("\n", $buffer->getScrollback());
        $this->assertSame(1, substr_count($committed, '3 tool calls'));
        $this->assertMatchesRegularExpression('/3 tool calls[^\n]*\n[^\n]*bash ×3 *\n\s*· BOUNDARY/', $committed);

        $state->compactGroups = false;
        $screen->setTranscriptBlocks([$history, ...$calls, ...$results, $boundary]);
        $tui->requestRender(force: true);
        $this->assertSame(1, substr_count($render(), "\x1b[2J"));
        $this->assertStringNotContainsString("\x1b[2J", $render());
        $replayed = implode("\n", $buffer->getScrollback());
        $this->assertStringNotContainsString('3 tool calls', $replayed);
        $this->assertSame(3, substr_count($replayed, '  ● bash'));
        foreach (range(1, 3) as $i) {
            $this->assertStringContainsString('    $ echo parallel-'.$i, $replayed);
            $this->assertSame(1, substr_count($replayed, 'output-'.$i));
        }
    }

    public function testCompactGroupShowsActivityWhileLiveAndCommitsFoldedNoticeOnce(): void
    {
        $output = new VirtualTerminal(columns: 100, rows: 24);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(100);
        $terminal->method('getRows')->willReturn(24);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('write')->willReturnCallback($output->write(...));
        $tui = new SessionTui(terminal: $terminal, committedRegions: true);
        $state = new TranscriptDisplayState(compactGroups: true);
        $screen = new ChatScreen(new DefaultTheme(new ThemePalette('test', [])), 'split', new PromptEditor(), displayState: $state);
        $screen->mount($tui);
        $buffer = new ScreenBuffer(width: 100, height: 24);
        $render = static function () use ($tui, $output, $buffer): string {
            $tui->requestRender();
            $tui->processRender();
            $delta = $output->consumeOutput();
            $buffer->write($delta);

            return $delta;
        };
        $history = new TranscriptBlock('history', TranscriptBlockKindEnum::System, 'split', 1, str_repeat("history\n", 40));
        $read = new TranscriptBlock('read', TranscriptBlockKindEnum::ToolCall, 'split', 2, 'read', ['tool_name' => 'read', 'tool_call_id' => 'read', 'arguments' => ['path' => 'b.txt']]);
        $bash = new TranscriptBlock('bash', TranscriptBlockKindEnum::ToolCall, 'split', 3, 'bash', ['tool_name' => 'bash', 'tool_call_id' => 'bash', 'arguments' => ['command' => 'ls']]);
        $thinking = new TranscriptBlock('thinking', TranscriptBlockKindEnum::AssistantThinking, 'split', 4, 'private reasoning', streaming: true);
        $screen->setTranscriptBlocks([$history, $read, $bash, $thinking]);
        $render();
        $this->assertStringContainsString('  ◐ 2 tool calls', $buffer->getScreen());
        $this->assertStringContainsString('    ⎿ read  path: b.txt', $buffer->getScreen());
        $this->assertStringContainsString('    ⎿ bash  $ ls', $buffer->getScreen());
        $this->assertStringContainsString('    ⎿ Thinking…', $buffer->getScreen());
        $this->assertStringContainsString('    ⎿ read ×1, bash ×1', $buffer->getScreen());
        $this->assertStringNotContainsString('private reasoning', $buffer->getScreen());
        $openScrollback = $buffer->getScrollback();

        // One poll delivers both results and the cap notice of the first call.
        $readResult = new TranscriptBlock('read-result', TranscriptBlockKindEnum::ToolResult, 'split', 5, 'read completed', ['tool_name' => 'read', 'tool_call_id' => 'read', 'is_error' => false, 'compact_label' => true]);
        $bashResult = new TranscriptBlock('bash-result', TranscriptBlockKindEnum::ToolResult, 'split', 6, 'bash completed', ['tool_name' => 'bash', 'tool_call_id' => 'bash', 'is_error' => false]);
        $notice = new TranscriptBlock('model_notification_cap-read', TranscriptBlockKindEnum::System, 'split', 7, "[Output capped: 26964 chars (~6741 tokens) > 20000-char cap]\nSaved full output: /tmp/cap-read.txt", [
            'source' => 'output_cap', 'kind' => 'output_capped', 'severity' => 'warning', 'notification_id' => 'cap-read', 'tool_call_id' => 'read',
        ]);
        $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$readResult, $bashResult, $notice]));
        $this->assertStringNotContainsString("\x1b[2J", $render());
        $this->assertSame($openScrollback, $buffer->getScrollback());
        $this->assertStringContainsString("  ◐ 2 tool calls\n    ⎿ Thinking…\n    ⎿ read ×1 (1 capped), bash ×1", $buffer->getScreen());
        $this->assertStringNotContainsString('Output capped', $buffer->getScreen());

        // Thinking stops: the done form replaces the live rows without a replay.
        $stopped = $thinking->with(streaming: false);
        $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$stopped]));
        $this->assertStringNotContainsString("\x1b[2J", $render());
        $this->assertSame($openScrollback, $buffer->getScrollback());
        $this->assertStringContainsString("  ● 2 tool calls\n    ⎿ read ×1 (1 capped), bash ×1", $buffer->getScreen());
        $this->assertStringNotContainsString('Thinking…', $buffer->getScreen());

        // A visible boundary commits the folded group once.
        $boundary = new TranscriptBlock('next', TranscriptBlockKindEnum::System, 'split', 8, "BOUNDARY\n".str_repeat("next\n", 40));
        $screen->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$boundary]));
        $this->assertStringNotContainsString("\x1b[2J", $render());
        $committed = implode("\n", $buffer->getScrollback());
        $this->assertSame(1, substr_count($committed, '2 tool calls'));
        $this->assertMatchesRegularExpression('/2 tool calls[^\n]*\n[^\n]*read ×1 \(1 capped\), bash ×1 *\n\s*· BOUNDARY/', $committed);
        $this->assertStringNotContainsString('Output capped', $committed.$buffer->getScreen());

        // Ctrl+G: the ordinary transcript replays once and prints the notice in full.
        $state->compactGroups = false;
        $screen->setTranscriptBlocks([$history, $read, $bash, $stopped, $readResult, $bashResult, $notice, $boundary]);
        $tui->requestRender(force: true);
        $this->assertSame(1, substr_count($render(), "\x1b[2J"));
        $replayed = implode("\n", $buffer->getScrollback());
        $this->assertStringNotContainsString('tool calls', $replayed);
        $this->assertStringContainsString('[Output capped: 26964 chars (~6741 tokens) > 20000-char cap]', $replayed);
    }

    public function testShortSessionCompletionShrinkKeepsFooterAtLastOwnedRow(): void
    {
        $output = new VirtualTerminal(columns: 100, rows: 30);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(100);
        $terminal->method('getRows')->willReturn(30);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('write')->willReturnCallback($output->write(...));
        $tui = new SessionTui(terminal: $terminal, committedRegions: true);
        $theme = new DefaultTheme(new ThemePalette('test', []));
        $screen = new ChatScreen($theme, 'SHORT_SESSION_FOOTER', new PromptEditor());
        $screen->mount($tui);
        $screen->setTranscriptBlocks([new TranscriptBlock('short', TranscriptBlockKindEnum::System, 'short', 1, 'SHORT_TRANSCRIPT')]);
        $buffer = new ScreenBuffer(width: 100, height: 30);
        $render = static function () use ($tui, $output, $buffer): void {
            $tui->requestRender();
            $tui->processRender();
            $buffer->write($output->consumeOutput());
        };
        $render();
        $history = $buffer->getScrollback();
        $menu = new CompletionMenu($theme);
        $state = new CompletionState();
        $state->open(array_map(static fn (int $i): CompletionSuggestion => new CompletionSuggestion('CHOICE_'.$i, 'insert', '', 0, 0), range(1, 10)));
        $menu->open($screen, $state, $terminal);
        $render();
        $rows = explode("\n", $buffer->getScreen());
        $footerRows = array_keys(array_filter($rows, static fn (string $row): bool => str_contains($row, 'SHORT_SESSION_FOOTER')));
        $this->assertCount(1, $footerRows);
        $lastOwnedRow = $footerRows[0];
        $this->assertStringContainsString('CHOICE_1', $buffer->getScreen());
        $this->assertSame($history, $buffer->getScrollback());

        $state->open([new CompletionSuggestion('NARROW_CHOICE', 'insert', '', 0, 0)]);
        $menu->open($screen, $state, $terminal);
        $render();
        $this->assertStringContainsString('NARROW_CHOICE', $buffer->getScreen());
        $this->assertStringNotContainsString('CHOICE_1', $buffer->getScreen());
        $this->assertStringContainsString('SHORT_SESSION_FOOTER', explode("\n", $buffer->getScreen())[$lastOwnedRow] ?? '');
        $this->assertSame($history, $buffer->getScrollback());

        $menu->close($screen);
        $render();
        $this->assertStringNotContainsString('NARROW_CHOICE', $buffer->getScreen());
        $this->assertStringContainsString('SHORT_TRANSCRIPT', $buffer->getScreen());
        $this->assertStringContainsString('SHORT_SESSION_FOOTER', explode("\n", $buffer->getScreen())[$lastOwnedRow] ?? '');
        $this->assertSame($history, $buffer->getScrollback());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTextFollowUpCommitsAfterAbandonedOrInterruptedTool(bool $started): void
    {
        $output = new VirtualTerminal(columns: 100, rows: 30);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(100);
        $terminal->method('getRows')->willReturn(30);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('write')->willReturnCallback($output->write(...));
        $tui = new SessionTui(terminal: $terminal, committedRegions: true);
        $theme = new DefaultTheme(new ThemePalette('test', []));
        $screen = new ChatScreen($theme, 'interrupted', new PromptEditor());
        $screen->mount($tui);
        $buffer = new ScreenBuffer(width: 100, height: 30);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new AssistantStreamProjectionSubscriber());
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $dispatcher->addSubscriber(new CancellationProjectionSubscriber());
        $dispatcher->addSubscriber(new RunLifecycleProjectionSubscriber());
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $apply = static function (string $type, array $payload) use ($projector, $screen, $tui, $output, $buffer): void {
            $projector->accept(new RuntimeEvent($type, 'interrupted', 0, $payload));
            $screen->applyTranscriptChangeSet($projector->drainChanges());
            $tui->requestRender();
            $tui->processRender();
            $buffer->write($output->consumeOutput());
        };
        $apply('tool_call.arguments_completed', ['tool_call_id' => 'call', 'tool_name' => 'bash', 'arguments' => ['command' => 'work']]);
        if ($started) {
            $apply('tool_execution.started', ['tool_call_id' => 'call', 'tool_name' => 'bash']);
            $apply('tool_execution.output_delta', ['tool_call_id' => 'call', 'delta' => "\nPARTIAL_OUTPUT"]);
            $apply('run.failed', ['error' => 'Permanent worker failure']);
            $this->assertStringContainsString('PARTIAL_OUTPUT', $buffer->getScreen());
            $this->assertStringContainsString('Cancelled', $buffer->getScreen());
            $this->assertStringNotContainsString('Running…', $buffer->getScreen());
            $result = array_column($projector->blocks(), null, 'id')['tool_result_call'];
            $this->assertTrue($result->meta['cancelled']);
            $this->assertFalse($result->streaming);
        } else {
            $apply('turn.cancelled', []);
            $apply('run.cancelled', []);
        }
        $apply('assistant.message_completed', ['message_id' => 'follow-up', 'text' => 'FOLLOW_UP_ANSWER']);
        $nodes = new TranscriptMountedWidget($theme);
        $nodes->setBlocks($projector->blocks());
        foreach ($nodes->all() as $node) {
            $this->assertTrue($node->isFinal(), 'Interrupted work must not hold back the completed text-only follow-up.');
        }
        $apply('assistant.message_completed', ['message_id' => 'later', 'text' => implode("\n", array_fill(0, 60, 'LATER_TEXT'))]);
        $this->assertSame(1, substr_count(implode("\n", $buffer->getScrollback()), 'FOLLOW_UP_ANSWER'));
        if ($started) {
            $this->assertStringContainsString('PARTIAL_OUTPUT', implode("\n", $buffer->getScrollback()));
        }
    }

    public function testOverlayMountsAreTransientAndCanBeRemovedTogether(): void
    {
        $this->screen->mount($this->tui);
        $before = new TextWidget('question');
        $after = new ContainerWidget();
        $after->add(new TextWidget('completion'));
        $this->screen->insertOverlayBeforeEditor($before);
        $this->screen->insertOverlayAfterEditor($after);

        $this->assertTrue($before->isTransient());
        $this->assertTrue($after->isTransient());
        $this->assertTrue($this->screen->removeAllOverlays());
        $this->assertFalse($this->screen->hasInputOverlay());
        $this->assertFalse($this->screen->removeAllOverlays());
    }

    public function testBackgroundRowsStayBelowEditorAcrossOverlayAndAttentionRemoval(): void
    {
        $harness = new VirtualTuiHarness(columns: 90, rows: 30);
        $screen = $harness->screen();
        $screen->promptEditor()->setText('EDITOR_ANCHOR');
        $rows = [
            ['kind' => 'agent', 'label' => 'scout [⚠ needs input, backgrounded] 2% 4.5k/272k model', 'status' => ''],
            ['kind' => 'fork', 'label' => 'fork [⚠ needs input, backgrounded]', 'status' => ''],
        ];
        $screen->setBackgroundRows($rows);
        $overlay = new TextWidget(text: 'QUESTION_ANCHOR');
        $screen->insertOverlayBeforeEditor($overlay);
        $text = $harness->plainScreenText();
        $this->assertLessThan(strpos($text, 'EDITOR_ANCHOR'), strpos($text, 'QUESTION_ANCHOR'));
        $this->assertStringNotContainsString('scout [', $text);
        $screen->removeOverlay($overlay);
        $screen->setBackgroundRows([$rows[0]]);
        $text = $harness->plainScreenText();
        $this->assertLessThan(strpos($text, 'scout ['), strpos($text, 'EDITOR_ANCHOR'));
        $this->assertStringNotContainsString('fork [', $text);
        $screen->setBackgroundRows([]);
        $this->assertStringNotContainsString('needs input', $harness->plainScreenText());
    }

    public function testQueuedMessagesNormalizePastedTabsAndWrapToTheTerminal(): void
    {
        $harness = new VirtualTuiHarness(columns: 40, rows: 40);
        $harness->screen()->syncQueuedUserMessages([
            'key' => "PHPUnit tests\tpass\t1m32s\thttps://github.com/symfony/symfony/actions/runs/19999999999",
        ]);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('⏳ PHPUnit tests   pass   1m32s', $text);
        $this->assertStringNotContainsString("\t", $text);
        $harness->screen()->syncQueuedUserMessages([]);
        $this->assertStringNotContainsString('PHPUnit tests', $harness->plainScreenText());
    }

    public function testRealQuestionKeepsPriorityOverBackgroundRowsOnShortTerminal(): void
    {
        $harness = new VirtualTuiHarness(columns: 80, rows: 10);
        $screen = $harness->screen();
        $screen->setBackgroundRows(array_fill(0, 4, ['kind' => 'agent', 'label' => 'BACKGROUND_ANCHOR', 'status' => 'running']));
        $question = new QuestionOverlayWidget();
        $question->add(new TextWidget('Human input required'));
        $question->add(new MarkdownWidget('QUESTION_ANCHOR'));
        $question->add(new SelectListWidget(items: [['value' => 'yes', 'label' => 'ANSWER_ANCHOR']]));
        $screen->insertOverlayBeforeEditor($question);
        $screen->compactHeaderWidget()->setSnapshot(new CompactHeaderSnapshot(skills: ['testing']));
        foreach (['EDITOR_ANCHOR', "EDITOR_ANCHOR\nsecond line"] as $draft) {
            $screen->promptEditor()->setText($draft);
            $text = $harness->plainScreenText();
            $this->assertStringContainsString('QUESTION_ANCHOR', $text);
            $this->assertStringContainsString('ANSWER_ANCHOR', $text);
            $this->assertStringContainsString('EDITOR_ANCHOR', $text);
            $this->assertStringNotContainsString('BACKGROUND_ANCHOR', $text);
        }
        $screen->removeOverlay($question);
        $this->assertStringContainsString('BACKGROUND_ANCHOR', $harness->plainScreenText());
    }

    public function testBackgroundMetadataInvalidatesOnlyChangedRowsAndIdenticalTextIsNoOp(): void
    {
        $harness = new VirtualTuiHarness();
        $screen = $harness->screen();
        $screen->promptEditor()->setText('UNCHANGED_EDITOR');
        $rows = [['kind' => 'fork', 'label' => 'fork 7% 19.3k/272k model', 'status' => '']];
        $screen->setBackgroundRows($rows);
        $harness->render();
        $harness->terminal()->clearOutput();
        $rows[0]['label'] = 'fork 9% 23.4k/272k model';
        $harness->tui()->onTick(static fn () => $screen->setBackgroundRows($rows));
        $harness->tui()->tick();
        $harness->tui()->processRender();
        $output = $harness->terminal()->consumeOutput();
        $this->assertStringContainsString('23.4k', $output);
        $this->assertStringNotContainsString('UNCHANGED_EDITOR', $output);
        $this->assertStringNotContainsString("\033[2J", $output);
        $this->assertStringNotContainsString("\033[H", $output);
        $screen->setBackgroundRows($rows);
        $harness->tui()->tick();
        $this->assertSame('', $harness->terminal()->consumeOutput());
    }

    public function testAfterEditorOverlayStaysBeforeBackgroundRowsAndReservesItsHeight(): void
    {
        $harness = new VirtualTuiHarness(columns: 48, rows: 30, sessionId: 'overlay');
        $screen = $harness->screen();
        $screen->promptEditor()->setText('EDITOR_ANCHOR');
        $rows = [];
        foreach (range(1, 4) as $index) {
            $rows[] = ['kind' => 'agent', 'label' => 'ACTIVE_'.$index, 'status' => 'running'];
        }
        $screen->setBackgroundRows($rows);
        $overlay = new TextWidget(text: "COMPLETION_ONE\nCOMPLETION_TWO");
        $screen->insertOverlayAfterEditor($overlay);
        foreach ([30, 10] as $height) {
            $harness->terminal()->simulateResize(48, $height);
            $text = $harness->plainScreenText();
            foreach (['EDITOR_ANCHOR', 'COMPLETION_ONE', 'COMPLETION_TWO', 'ACTIVE_1', 'session overlay'] as $anchor) {
                $this->assertStringContainsString($anchor, $text);
            }
            $this->assertLessThan(strpos($text, 'COMPLETION_ONE'), strpos($text, 'EDITOR_ANCHOR'));
            $this->assertLessThan(strpos($text, 'ACTIVE_1'), strpos($text, 'COMPLETION_TWO'));
            $this->assertLessThan(strpos($text, 'session overlay'), strpos($text, 'ACTIVE_1'));
        }
        $overlay->setText("COMPLETION_ONE\nCOMPLETION_TWO\nCOMPLETION_THREE");
        $text = $harness->plainScreenText();
        $this->assertStringContainsString('EDITOR_ANCHOR', $text);
        $this->assertStringContainsString('COMPLETION_THREE', $text);
        $this->assertStringContainsString('+4 more', $text);
        $screen->removeOverlay($overlay);
        $text = $harness->plainScreenText();
        $this->assertStringNotContainsString('COMPLETION_', $text);
        $this->assertStringContainsString('ACTIVE_4', $text);
        $this->assertStringNotContainsString('more', $text);
    }

    public function testMixedBackgroundRowsAtNarrowTerminalKeepEditorUsable(): void
    {
        $harness = new VirtualTuiHarness(columns: 48, rows: 20);
        $screen = $harness->screen();
        $screen->promptEditor()->setText('EDITOR_ANCHOR');
        $rows = [];
        foreach (['agent', 'fork', 'bash', 'code_mode'] as $kind) {
            $rows[] = ['kind' => $kind, 'label' => $kind.' '.str_repeat('long label ', 20), 'status' => 'running'];
        }
        $screen->setBackgroundRows($rows);
        $text = $harness->plainScreenText();
        $this->assertStringContainsString('EDITOR_ANCHOR', $text, $text);
        foreach (['agent', 'fork', 'bash', 'code_mode'] as $kind) {
            $this->assertStringContainsString($kind.' [running]', $text, $text);
        }
        $harness->terminal()->simulateResize(48, 12);
        $text = $harness->plainScreenText();
        $this->assertStringContainsString('EDITOR_ANCHOR', $text, $text);
    }

    // ── Pre-mount safety ──

    #[Test]
    public function testPersistentWriteReplacesTransientLifetimeWithIdenticalText(): void
    {
        $harness = new VirtualTuiHarness();
        $screen = $harness->screen();
        $screen->setTransientStatus('notice', 'Same visible text');
        $screen->setStatus('notice', 'Same visible text');
        $screen->clearTransientStatuses();
        $this->assertStringContainsString('Same visible text', $harness->plainScreenText());

        $screen->setTransientStatus('notice', 'Same visible text');
        $screen->clearTransientStatuses();
        $this->assertStringNotContainsString('Same visible text', $harness->plainScreenText());
    }

    #[Test]
    public function testInsertOverlayBeforeEditorThrowsBeforeMount(): void
    {
        $overlay = new TextWidget(text: 'test-overlay');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('insertOverlayBeforeEditor() requires ChatScreen to be mounted first');

        $this->screen->insertOverlayBeforeEditor($overlay);
    }

    #[Test]
    public function testRemoveOverlaySafeBeforeMount(): void
    {
        $overlay = new TextWidget(text: 'test-overlay');

        // Must not throw when called before mount.
        $this->screen->removeOverlay($overlay);

        // No assertion needed — if it throws, the test fails.
        $this->addToAssertionCount(1);
    }

    // ── Insertion order ──

    #[Test]
    public function testInsertOverlayBeforeEditorPlacesOverlayNotAfterFooter(): void
    {
        // 1. Mount ChatScreen to populate the widget tree.
        $this->screen->mount($this->tui);

        $initialCount = \count($this->getRootChildren());

        // 2. Create a uniquely-named overlay and insert it.
        $overlay = new TextWidget(text: 'approval-overlay');
        $overlay->setId('approval-overlay');

        $this->screen->insertOverlayBeforeEditor($overlay);

        // 3. Inspect the root container's children.
        $children = $this->getRootChildren();

        // Widget count increased by exactly 1.
        $this->assertCount($initialCount + 1, $children, 'Root should have one more child after overlay insertion');

        // Overlay exists.
        $ids = array_map(static fn (AbstractWidget $w) => $w->getId(), $children);
        $this->assertContains('approval-overlay', $ids, 'Overlay widget must be present in root container');

        // Overlay is not the last child — footer must be after it.
        // ChatScreen::mount() appends footer last; insertOverlayBeforeEditor()
        // re-adds footer as the last step, so it should always be last.
        $lastIdx = \count($children) - 1;
        $overlayIdx = array_search('approval-overlay', $ids, true);
        $this->assertLessThan($lastIdx, $overlayIdx, 'Overlay must not appear after footer');
    }

    // ── Removal ──

    #[Test]
    public function testRemoveOverlayRemovesWidget(): void
    {
        $this->screen->mount($this->tui);

        $overlay = new TextWidget(text: 'approval-overlay');
        $overlay->setId('approval-overlay');

        $this->screen->insertOverlayBeforeEditor($overlay);

        $initialCount = \count($this->getRootChildren());

        // Verify overlay is present.
        $idsBefore = array_map(static fn (AbstractWidget $w) => $w->getId(), $this->getRootChildren());
        $this->assertContains('approval-overlay', $idsBefore, 'Overlay must be present before removal');

        // Remove overlay.
        $this->screen->removeOverlay($overlay);

        // Verify overlay is gone and count decreased.
        $childrenAfter = $this->getRootChildren();
        $idsAfter = array_map(static fn (AbstractWidget $w) => $w->getId(), $childrenAfter);

        $this->assertNotContains('approval-overlay', $idsAfter, 'Overlay must be removed from the widget tree');
        $this->assertCount($initialCount - 1, $childrenAfter, 'Root should have one fewer child after overlay removal');
    }

    #[Test]
    public function testMissingThinkingTokenRendersEditorBorderUnstyled(): void
    {
        // Green is the only palette colour, so its SGR can only come from the editor frame.
        $harness = new VirtualTuiHarness(palette: new ThemePalette('sparse', [
            ThemeColorEnum::ThinkingMedium->value => 'green',
        ]));

        $harness->screen()->applyEditorBorderColor('medium');
        $this->assertStringContainsString("\x1b[32m─", $this->renderedFrame($harness));

        // thinking_high is absent from the palette: the frame falls back to the
        // default foreground instead of throwing or keeping the medium colour.
        $harness->screen()->applyEditorBorderColor('high');
        $frame = $this->renderedFrame($harness);
        $this->assertStringContainsString('─', $frame);
        $this->assertStringNotContainsString("\x1b[32m", $frame);
    }

    /**
     * Draft sessions (empty session ID) produce no default footer
     * segment, leaving only extension-contributed footer content.
     */
    #[Test]
    public function testDraftFooterHasNoSessionSegment(): void
    {
        $draftScreen = new ChatScreen(
            theme: $this->getTestTheme(),
            sessionId: '',
            promptEditor: new PromptEditor());

        $draftScreen->mount($this->tui);

        // Reflect into the draft screen's footer data provider.
        $screenRef = new \ReflectionClass($draftScreen);
        $fdProp = $screenRef->getProperty('footerDataProvider');
        /** @var FooterDataProvider $fd */
        $fd = $fdProp->getValue($draftScreen);

        $segments = $fd->getSegments();
        $this->assertEmpty(
            $segments,
            'Draft session with empty ID must produce zero default footer segments.',
        );
    }

    // ── Helpers ──

    /**
     * Reflect into the Tui's private $root container and return its children.
     *
     * @return list<AbstractWidget>
     */
    private function getRootChildren(): array
    {
        $tuiRef = new \ReflectionClass($this->tui);
        $rootProp = $tuiRef->getProperty('root');
        /** @var ContainerWidget $root */
        $root = $rootProp->getValue($this->tui);

        return array_values($root->all());
    }

    /**
     * Return a real ChatScreen-compatible theme for constructing
     * additional screens without leaking the setUp instance.
     */
    private function getTestTheme(): TuiTheme
    {
        return new readonly class implements TuiTheme {
            public function color(ThemeColorEnum $color, string $text): string
            {
                return $text;
            }

            public function muted(string $text): string
            {
                return $text;
            }

            public function success(string $text): string
            {
                return $text;
            }

            public function warning(string $text): string
            {
                return $text;
            }

            public function error(string $text): string
            {
                return $text;
            }

            public function getPalette(): ThemePalette
            {
                return new ThemePalette(name: 'test', colors: []);
            }
        };
    }

    private function renderedFrame(VirtualTuiHarness $harness): string
    {
        $harness->terminal()->clearOutput();

        return $harness->ansiOutput();
    }
}
