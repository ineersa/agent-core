<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Screen;

use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Handler\ToolExecutor;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Hook\LlmRequestRetryObserverInterface;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Model\PlatformInvocationResult;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\LlmProviderErrorClassifier;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\Retry\LlmRequestRetryExecutor;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\Retry\LlmRequestRetryPolicy;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\Builder\ToolCallBuilder;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptChangeSet;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ModelNotificationProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\RunLifecycleProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ToolProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\StreamingMarkdownTranscriptWidget;
use Ineersa\Tui\Transcript\ThemeStyleSheetFactory;
use Ineersa\Tui\Transcript\ToolExchangeTranscriptWidget;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use Ineersa\Tui\Transcript\TranscriptMountedWidget;
use Ineersa\Tui\Transcript\TranscriptVisualNode;
use Ineersa\Tui\Transcript\TranscriptVisualProjector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult as SymfonyToolResult;
use Symfony\AI\Platform\Result\ToolCall as SymfonyToolCall;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Loop\TickScheduler;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\MarkdownWidget;
use Symfony\Component\Tui\Widget\TextWidget;

/**
 * Virtual proof for the production mounted transcript subtree.
 *
 * Test thesis: output-only product tests can stay green while Markdown widgets
 * remain detached, stylesheet selectors stay inactive, or reconciliation recreates
 * visual nodes. These cases prove live WidgetContext theming, identity-preserving
 * streaming/tool reconciliation, granular tail append/removal, content-only tail
 * stream identity preservation, and mid-list generic TextWidget update order.
 * Patch contract for pure stream is proven on TranscriptVisualProjector directly.
 */
final class TuiMountedTranscriptVirtualTest extends TestCase
{
    private const string SESSION_ID = 'virtual-mounted-transcript';

    public function testCompactActivityBoundsRunningLinesAndFoldsThinkingOnly(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID, displayState: new TranscriptDisplayState(compactGroups: true));
        $harness->screen()->setWorkingVisible(false);
        $thinking = new TranscriptBlock('thinking', TranscriptBlockKindEnum::AssistantThinking, self::SESSION_ID, 1, "REASONING_ONE\nREASONING_TWO", streaming: true);
        $harness->screen()->setTranscriptBlocks([$thinking]);
        $text = $harness->plainScreenText();
        $this->assertMatchesRegularExpression('/^  ◐ Thinking$/m', $text);
        $this->assertStringNotContainsString('REASONING_', $text);
        $harness->screen()->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$thinking->with(streaming: false)]));
        $this->assertMatchesRegularExpression('/^  ● Thinking$/m', $harness->plainScreenText());
        $done = $thinking->with(streaming: false, meta: [TranscriptProjectionState::MESSAGE_COMPLETED_META_KEY => true, 'duration_ms' => 1200]);
        $harness->screen()->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$done]));
        $this->assertStringContainsString('● Thinking · 1s', $harness->plainScreenText());

        $calls = [];
        foreach (range(1, 5) as $i) {
            $calls[] = new TranscriptBlock('call-'.$i, TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, $i + 1, 'bash', [
                'tool_name' => 'bash', 'tool_call_id' => 'overflow-'.$i, 'arguments' => ['command' => 'echo overflow-'.$i],
            ]);
        }
        $harness->screen()->applyTranscriptChangeSet(TranscriptChangeSet::incremental($calls));
        $text = $harness->plainScreenText();
        $this->assertStringContainsString('5 tool calls', $text);
        $this->assertSame(3, substr_count($text, '    ⎿ bash  $ echo overflow-'));
        $this->assertStringContainsString('+2 more', $text);
        $this->assertStringNotContainsString('overflow-4', $text);
        $this->assertStringNotContainsString('REASONING_', $text);
    }

    public function testCompactActivityFoldsCappedNoticeThatTheOrdinaryViewKeeps(): void
    {
        // Real projection: the notice is the System block a tool_result_replace notification emits.
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $dispatcher->addSubscriber(new ModelNotificationProjectionSubscriber(AttributeSerializerValidatorTestFactory::denormalizer()));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $seq = 0;
        foreach (['read' => ['path' => 'b.txt'], 'bash' => ['command' => 'ls']] as $tool => $arguments) {
            $projector->accept(new RuntimeEvent('tool_call.arguments_completed', self::SESSION_ID, ++$seq, ['tool_call_id' => $tool, 'tool_name' => $tool, 'arguments' => $arguments]));
            $projector->accept(new RuntimeEvent('tool_execution.completed', self::SESSION_ID, ++$seq, ['tool_call_id' => $tool, 'tool_name' => $tool, 'result' => 'output of '.$tool]));
        }
        $projector->accept(new RuntimeEvent('model.notification', self::SESSION_ID, ++$seq, [
            'id' => 'cap-read',
            'source' => 'output_cap',
            'kind' => 'output_capped',
            'severity' => 'warning',
            'delivery' => 'tool_result_replace',
            'text' => "[Output capped: 26964 chars (~6741 tokens) > 20000-char cap]\nSaved full output: /tmp/cap-read.txt\n\nNext: use a focused follow-up, e.g.\n- bash(command: \"wc -l /tmp/cap-read.txt\")",
            'tool_call_id' => 'read',
            'tool_name' => 'read',
            'metadata' => ['saved_path' => '/tmp/cap-read.txt'],
        ]));

        $compact = new VirtualTuiHarness(sessionId: self::SESSION_ID, displayState: new TranscriptDisplayState(compactGroups: true));
        $compact->screen()->setWorkingVisible(false);
        $compact->screen()->setTranscriptBlocks($projector->blocks());
        $text = $compact->plainScreenText();
        $this->assertStringContainsString('● 2 tool calls', $text);
        $this->assertStringContainsString('⎿ read ×1 (1 capped), bash ×1', $text);
        $this->assertStringNotContainsString('Output capped', $text);
        $this->assertStringNotContainsString('/tmp/cap-read.txt', $text);

        $ordinary = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $ordinary->screen()->setWorkingVisible(false);
        $ordinary->screen()->setTranscriptBlocks($projector->blocks());
        $text = $ordinary->plainScreenText();
        $this->assertStringNotContainsString('tool calls', $text);
        $this->assertStringContainsString('[Output capped: 26964 chars (~6741 tokens) > 20000-char cap]', $text);
        $this->assertStringContainsString('Saved full output: /tmp/cap-read.txt', $text);
    }

    public function testOrdinaryTailExchangesRenderLikeFreshMountedHistory(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID, columns: 120, rows: 60);
        $harness->screen()->setWorkingVisible(false);
        $history = [new TranscriptBlock('initial', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, 1, 'Retained history')];
        $harness->screen()->setTranscriptBlocks($history);
        $meta = ['tool_call_id' => 'mounted-tail', 'tool_name' => 'bash', 'arguments' => ['command' => 'printf hello']];
        $batch = [...$meta, 'tool_call_id' => 'mounted-batch'];
        $deltas = [
            [new TranscriptBlock('next-user', TranscriptBlockKindEnum::UserMessage, self::SESSION_ID, 2, 'Next turn')],
            [new TranscriptBlock('tail-call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 3, 'bash', $meta)],
            [new TranscriptBlock('intervening', TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, 4, 'While waiting')],
            [new TranscriptBlock('tail-result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 5, 'unique-tail-output', [...$meta, 'result' => 'unique-tail-output'])],
            [new TranscriptBlock('batch-call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 6, 'bash', $batch),
                new TranscriptBlock('batch-result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 7, 'unique-batch-output', [...$batch, 'result' => 'unique-batch-output'])],
        ];
        foreach ($deltas as $delta) {
            $harness->screen()->applyTranscriptChangeSet(TranscriptChangeSet::incremental($delta));
            array_push($history, ...$delta);
            $reference = new VirtualTuiHarness(sessionId: self::SESSION_ID, columns: 120, rows: 60);
            $reference->screen()->setWorkingVisible(false);
            $reference->screen()->setTranscriptBlocks($history);
            $this->assertSame($reference->plainScreenText(), $harness->plainScreenText());
        }
        $this->assertSame(1, substr_count($harness->plainScreenText(), 'unique-tail-output'));
        $this->assertSame(1, substr_count($harness->plainScreenText(), 'unique-batch-output'));
    }

    public function testCompletedSubagentCardAndHandoffRenderInMountedTranscript(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID, columns: 120, rows: 60);
        $handoff = "# Handoff\n\nMounted handoff finding.\n\n".implode("\n", array_map(
            static fn (int $line): string => '- handoff detail '.$line,
            range(1, 12),
        ));
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'subagent-mounted',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 1,
                text: "Subagent scout completed.\n\nHandoff:\n\n".$handoff,
                meta: [
                    'tool_name' => 'subagent',
                    'details' => ['handoff_markdown' => $handoff, 'handoff_summary' => 'Subagent scout completed.'],
                    'subagent_progress' => new SubagentProgressSnapshotDTO(
                        status: 'completed',
                        agentName: 'scout',
                        artifactId: 'agent_virtual_mounted',
                        agentRunId: 'child-run-mounted',
                        taskSummary: 'Inspect mounted transcript rendering',
                        model: 'deepseek/deepseek-v4-flash',
                        reasoning: 'medium',
                        llmStepCount: 3,
                        artifactPath: 'artifacts/agents/agent_virtual_mounted',
                    ),
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $plain = $harness->plainScreenText();
        $ansi = $harness->ansiOutput();
        $this->assertStringContainsString('✓ scout [completed]', $plain);
        $this->assertStringContainsString('Task Inspect mounted transcript rendering', $plain);
        $this->assertStringContainsString('Artifact artifacts/agents/agent_virtual_mounted', $plain);
        $this->assertStringContainsString('3 LLM steps', $plain);
        $this->assertStringContainsString('Handoff', $plain);
        $this->assertStringContainsString('Mounted handoff finding.', $plain);
        $this->assertStringContainsString('more line', $plain);
        $this->assertStringNotContainsString('handoff detail 12', $plain);
        $this->assertMatchesRegularExpression('/\x1b\[3m(?:\x1b\[[0-9;]*m)*… \d+ more lines?/', $ansi);
    }

    public function testExhaustedProviderErrorReachesRenderedTranscript(): void
    {
        $logger = new TestLogger();
        $executor = new LlmRequestRetryExecutor(
            policy: new LlmRequestRetryPolicy(maxRetries: 1, baseDelayMs: 0),
            clock: new MockClock(),
            retryObserver: $this->createStub(LlmRequestRetryObserverInterface::class),
            logger: $logger,
        );
        $result = $executor->execute(
            invoke: static fn () => new PlatformInvocationResult(
                assistantMessage: null,
                error: (new LlmProviderErrorClassifier())->classify([
                    'message' => 'Unexpected response code 402: {"error":"Grok Build usage balance exhausted"}',
                    'http_status_code' => 402,
                ]),
            ),
            isCancelled: static fn (): bool => false,
            runId: self::SESSION_ID,
            stepId: 'grok-failure',
        );
        $this->assertFalse($result->error['retryable']);
        $this->assertTrue($result->error['retry_exhausted']);
        $this->assertStringContainsString('Grok Build usage balance exhausted', $logger->records[0]['context']['reason']);

        $tui = new Tui(terminal: new VirtualTerminal(columns: 160, rows: 20));
        $transcript = new TranscriptMountedWidget(theme: new DefaultTheme(new ThemePalette('errors', [])), displayState: new TranscriptDisplayState(compactGroups: false));
        $tui->add($transcript);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new RunLifecycleProjectionSubscriber());
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $projector->accept(new RuntimeEvent('run.failed', self::SESSION_ID, 1, ['error' => $result->error['user_message']]));
        $transcript->applyChangeSet($projector->drainChanges());
        $rendered = AnsiUtils::stripAnsiCodes(implode("\n", $transcript->getContext()->renderWidget($transcript, new RenderContext(160, 20))));

        $this->assertStringContainsString('HTTP 402', $rendered);
        $this->assertStringContainsString('Grok Build usage balance exhausted', $rendered);
        $this->assertStringContainsString('after retries were exhausted', $rendered);
    }

    #[Test]
    public function testToolTimersTickIndependentlyAndFreezeAcrossReplay(): void
    {
        $originalClock = Clock::get();
        $clock = new MockClock('2026-09-08T12:00:00.250000+00:00');
        Clock::set($clock);
        $terminal = new VirtualTerminal(columns: 100, rows: 40);
        $tui = new Tui(terminal: $terminal);
        $transcript = new TranscriptMountedWidget(theme: new DefaultTheme(new ThemePalette('timers', [])), displayState: new TranscriptDisplayState(compactGroups: false));
        $tui->add($transcript);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(
            new SubagentProgressDisplayFormatter(),
            SubagentProgressSerializerTestSupport::denormalizer(),
        ));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        // Drive Symfony's real scheduler with explicit time, without a real-time interaction window.
        $scheduler = new \ReflectionProperty(Tui::class, 'tickScheduler')->getValue($tui);
        $this->assertInstanceOf(TickScheduler::class, $scheduler);
        $events = [];
        $accept = static function (string $type, array $payload) use (&$events, $projector, $transcript): void {
            $event = new RuntimeEvent($type, self::SESSION_ID, \count($events) + 1, $payload);
            $events[] = $event;
            $projector->accept($event);
            $transcript->applyChangeSet($projector->drainChanges());
        };
        $render = static fn (): string => AnsiUtils::stripAnsiCodes(implode("\n", $transcript->getContext()->renderWidget($transcript, new RenderContext(100, 40))));

        try {
            foreach (['first', 'second', 'third'] as $index => $id) {
                $accept('tool_execution.started', [
                    'tool_call_id' => $id, 'tool_name' => $id,
                    'arguments' => 'third' === $id ? [] : ['command' => 'pwd'],
                    'started_at' => \sprintf('2026-09-08T12:00:0%d+00:00', $index),
                ]);
            }
            $tui->requestRender();
            $tui->processRender();
            $this->assertStringContainsString('first · 0s', $render(), 'Live labels use whole seconds even on the initial render.');

            $accept('tool_execution.started', [
                'tool_call_id' => 'fast', 'tool_name' => 'fast', 'arguments' => ['path' => 'file.txt'],
                'started_at' => '2026-09-08T12:00:00+00:00',
            ]);
            $this->assertStringContainsString('fast · 0s', $render());
            $accept('tool_execution.completed', [
                'tool_call_id' => 'fast', 'result' => 'contents',
                'ended_at' => '2026-09-08T12:00:00.375000+00:00',
            ]);
            $this->assertStringContainsString('fast · 375ms', $render(), 'Completed fast calls retain millisecond precision over the same lifecycle.');

            $mounted = $transcript->all();
            $clock->modify('+5 seconds');
            $scheduler->runDue(1_000_000_000_000.0);
            $live = $render();
            $this->assertStringContainsString('first · 5s', $live);
            $this->assertStringContainsString('second · 4s', $live);
            $this->assertStringContainsString('third... · 3s', $live);
            $this->assertSame($mounted, $transcript->all(), 'Timer ticks must not replace or append transcript nodes.');
            $revision = $transcript->getRenderRevision();
            $scheduler->runDue(1_000_000_000_001.0);
            $this->assertSame($revision, $transcript->getRenderRevision(), 'Unchanged seconds do not invalidate the transcript.');

            foreach (['completed', 'failed', 'cancelled'] as $index => $status) {
                $id = ['first', 'second', 'third'][$index];
                $accept('tool_execution.'.$status, [
                    'tool_call_id' => $id, 'result' => $status,
                    'ended_at' => '2026-09-08T12:00:06.250000+00:00',
                ]);
            }
            $final = $render();
            $this->assertStringContainsString('first · 6s', $final);
            $this->assertStringContainsString('second · 5s', $final);
            $this->assertStringContainsString('third · 4s', $final);
            $this->assertNull($scheduler->getNextDelay(), 'Terminal cards release their scheduled ticks.');
            $clock->modify('+1 hour');
            $scheduler->runDue(1_000_000_003_600.0);
            $this->assertSame($final, $render());
            $projector->reset();
            foreach ($events as $event) {
                $projector->accept($event);
            }
            $transcript->setBlocks($projector->blocks());
            $this->assertSame($final, $render(), 'Replay must use canonical duration, not the replay clock.');
            $this->assertNull($scheduler->getNextDelay());
            $accept('tool_execution.started', [
                'tool_call_id' => 'detached', 'tool_name' => 'read',
                'started_at' => '2026-09-08T12:00:00+00:00',
            ]);
            $this->assertNotNull($scheduler->getNextDelay());
            $tui->clear();
            $this->assertNull($scheduler->getNextDelay(), 'Leaving a transcript releases live timer callbacks.');
        } finally {
            $tui->clear();
            $tui->stop();
            Clock::set($originalClock);
        }
    }

    #[Test]
    public function testMountedMarkdownReceivesLiveContextAndThemedSubElements(): void
    {
        $palette = new ThemePalette('mounted-markdown-theme', [
            ThemeColorEnum::MarkdownHeading->value => 'bright_magenta',
            ThemeColorEnum::MarkdownLink->value => 'bright_cyan',
            ThemeColorEnum::MarkdownCode->value => 'bright_yellow',
            ThemeColorEnum::MarkdownListBullet->value => 'bright_green',
            ThemeColorEnum::MarkdownQuote->value => 'bright_blue',
            ThemeColorEnum::MarkdownHr->value => 'bright_white',
        ]);
        $theme = new DefaultTheme($palette);
        $terminal = new VirtualTerminal(columns: 100, rows: 30);
        $tui = new Tui(terminal: $terminal);
        $tui->addStyleSheet((new ThemeStyleSheetFactory())->createMarkdown($palette));

        $transcript = new TranscriptMountedWidget(theme: $theme, displayState: new TranscriptDisplayState(compactGroups: false));
        $tui->add($transcript);
        // System markdown path has no role glyph prefix, so ATX headings remain at column 0
        // and CommonMark can parse them. This isolates WidgetContext stylesheet resolution.
        $transcript->setBlocks([
            new TranscriptBlock(
                id: 'system-md-1',
                kind: TranscriptBlockKindEnum::System,
                runId: self::SESSION_ID,
                seq: 1,
                text: "# Heading\n\nSee [docs](https://example.com) and `code`.\n\n- item one\n\n> quote line\n\n---\n",
                meta: ['style' => 'markdown'],
            ),
        ]);

        $tui->requestRender(force: true);
        $tui->processRender();

        $markdown = $this->findMarkdownWidgets($transcript);
        $this->assertCount(1, $markdown, 'Expected one mounted MarkdownWidget child');
        $md = $markdown[0];
        $this->assertNotNull($md->getContext(), 'Mounted MarkdownWidget must receive live WidgetContext');

        $headingStyle = $md->getContext()->resolveElement($md, 'heading');
        $linkStyle = $md->getContext()->resolveElement($md, 'link');
        $codeStyle = $md->getContext()->resolveElement($md, 'code');
        $this->assertNotNull($headingStyle->getColor());
        $this->assertSame([255, 0, 255], array_values($headingStyle->getColor()->toRgb()));
        $this->assertTrue($headingStyle->getBold());
        $this->assertNotNull($linkStyle->getColor());
        $this->assertSame([0, 255, 255], array_values($linkStyle->getColor()->toRgb()));
        $this->assertTrue($linkStyle->getUnderline(), 'Link style must keep underline while applying theme color');
        $this->assertNotNull($codeStyle->getColor());
        $this->assertSame([255, 255, 0], array_values($codeStyle->getColor()->toRgb()));

        $output = $terminal->getOutput();
        $this->assertStringContainsString('Heading', $output);
        $this->assertStringContainsString('docs', $output);
        $this->assertStringContainsString('code', $output);
        $this->assertStringNotContainsString('# Heading', $output, 'Rendered markdown must not keep raw heading delimiters');
        $this->assertStringNotContainsString('[docs](https://example.com)', $output, 'Rendered markdown must not keep raw link delimiters');
        $this->assertStringNotContainsString('`code`', $output, 'Rendered markdown must not keep raw code delimiters');
    }

    #[Test]
    public function testStreamingAndToolResultPreserveWrapperAndMarkdownIdentity(): void
    {
        [$transcript, $tui] = $this->attachedTranscript();

        $assistantStreaming = new TranscriptBlock(
            id: 'assistant-stream',
            kind: TranscriptBlockKindEnum::AssistantMessage,
            runId: self::SESSION_ID,
            seq: 1,
            text: 'Hello',
            streaming: true,
        );
        $toolCall = new TranscriptBlock(
            id: 'tool-call-1',
            kind: TranscriptBlockKindEnum::ToolCall,
            runId: self::SESSION_ID,
            seq: 2,
            text: 'read',
            meta: [
                'tool_name' => 'read',
                'tool_call_id' => 'call-stable-1',
                'arguments' => ['path' => './README.md'],
            ],
            streaming: true,
        );
        $transcript->setBlocks([$assistantStreaming, $toolCall]);
        $this->paint($tui);

        $childrenAfterMount = $transcript->all();
        $this->assertCount(2, $childrenAfterMount);
        $assistantWrapper = $childrenAfterMount[0];
        $toolWrapper = $childrenAfterMount[1];
        $this->assertInstanceOf(StreamingMarkdownTranscriptWidget::class, $assistantWrapper);
        $this->assertInstanceOf(ToolExchangeTranscriptWidget::class, $toolWrapper);
        $assistantMarkdown = $this->streamingMarkdown($assistantWrapper);
        $this->assertInstanceOf(MarkdownWidget::class, $assistantMarkdown);

        $assistantUpdated = $assistantStreaming->with(text: 'Hello world', streaming: true);
        $toolResult = new TranscriptBlock(
            id: 'tool-result-1',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: self::SESSION_ID,
            seq: 3,
            text: "file contents\nline two",
            meta: [
                'tool_name' => 'read',
                'tool_call_id' => 'call-stable-1',
                'is_error' => false,
            ],
        );
        $transcript->setBlocks([
            $assistantUpdated->with(streaming: false),
            $toolCall->with(streaming: false),
            $toolResult,
        ]);
        $this->paint($tui);

        $childrenAfterUpdate = $transcript->all();
        $this->assertCount(2, $childrenAfterUpdate, 'Tool call+result must remain one visual exchange node');
        $this->assertSame($assistantWrapper, $childrenAfterUpdate[0], 'Assistant visual wrapper identity must be stable');
        $this->assertSame($toolWrapper, $childrenAfterUpdate[1], 'Tool exchange wrapper identity must be stable across result arrival');
        $this->assertSame($assistantMarkdown, $this->streamingMarkdown($assistantWrapper), 'Assistant MarkdownWidget instance must be preserved across streaming updates');
        $this->assertStringContainsString('Hello world', $assistantMarkdown->getText());

        // Render through ChatScreen production path as product smoke for visible result text.
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            $assistantUpdated->with(streaming: false),
            $toolCall->with(streaming: false),
            $toolResult,
        ]);
        $harness->screen()->setWorkingVisible(false);
        $text = $harness->plainScreenText();
        $this->assertStringContainsString('Hello world', $text);
        $this->assertStringContainsString('read', $text);
        $this->assertStringContainsString('./README.md', $text);
        $this->assertStringNotContainsString('file contents', $text);
    }

    #[Test]
    public function testAssistantContentUpdateAdjacentToExchangeKeepsSemanticExchange(): void
    {
        // Thesis: content update of an assistant that neighbors a completed tool exchange
        // must not reclassify the exchange secondary as standalone GENERIC, remount, or
        // reorder the semantic ToolExchangeTranscriptWidget.
        [$transcript, $tui] = $this->attachedTranscript();

        $toolCall = new TranscriptBlock(
            id: 'tool-call-adj',
            kind: TranscriptBlockKindEnum::ToolCall,
            runId: self::SESSION_ID,
            seq: 1,
            text: 'read',
            meta: [
                'tool_name' => 'read',
                'tool_call_id' => 'call-adjacent-1',
                'arguments' => ['path' => './target.txt'],
            ],
        );
        $toolResult = new TranscriptBlock(
            id: 'tool-result-adj',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: self::SESSION_ID,
            seq: 2,
            text: "rewound contents\nline two",
            meta: [
                'tool_name' => 'read',
                'tool_call_id' => 'call-adjacent-1',
                'is_error' => false,
            ],
        );
        $assistantStreaming = new TranscriptBlock(
            id: 'assistant-after-exchange',
            kind: TranscriptBlockKindEnum::AssistantMessage,
            runId: self::SESSION_ID,
            seq: 3,
            text: 'partial after tool',
            streaming: true,
        );
        $transcript->setBlocks([$toolCall, $toolResult, $assistantStreaming]);
        $this->paint($tui);

        $before = $transcript->all();
        $this->assertCount(2, $before, 'Call+result collapse to one exchange before assistant');
        $exchangeWrapper = $before[0];
        $assistantWrapper = $before[1];
        $this->assertInstanceOf(ToolExchangeTranscriptWidget::class, $exchangeWrapper);
        $this->assertInstanceOf(StreamingMarkdownTranscriptWidget::class, $assistantWrapper);
        $exchangeNodeBefore = $this->semanticNode($exchangeWrapper);
        $this->assertNotNull($exchangeNodeBefore);
        $this->assertSame(TranscriptVisualNode::KIND_TOOL_EXCHANGE, $exchangeNodeBefore->kind);
        $this->assertSame($toolResult, $exchangeNodeBefore->secondary);

        $assistantUpdated = $assistantStreaming->with(text: 'partial after tool more tokens');
        $transcript->applyChangeSet(TranscriptChangeSet::incremental([$assistantUpdated]));
        $this->paint($tui);

        $after = $transcript->all();
        $this->assertCount(2, $after, 'Child count must stay exchange + assistant');
        $this->assertSame($exchangeWrapper, $after[0], 'Exchange widget identity must survive adjacent stream');
        $this->assertSame($assistantWrapper, $after[1], 'Assistant widget identity must survive stream');
        $exchangeNodeAfter = $this->semanticNode($exchangeWrapper);
        $this->assertNotNull($exchangeNodeAfter);
        $this->assertSame(TranscriptVisualNode::KIND_TOOL_EXCHANGE, $exchangeNodeAfter->kind);
        $this->assertSame($toolResult, $exchangeNodeAfter->secondary, 'Exchange secondary must remain the same ToolResult');
        $this->assertSame($toolCall, $exchangeNodeAfter->primary);
        $md = $this->streamingMarkdown($assistantWrapper);
        $this->assertInstanceOf(MarkdownWidget::class, $md);
        $this->assertStringContainsString('partial after tool more tokens', $md->getText());
    }

    #[Test]
    public function testTailAppendAndRemovalKeepExistingWrapperIdentity(): void
    {
        [$transcript, $tui] = $this->attachedTranscript();

        $user = new TranscriptBlock(
            id: 'user-1',
            kind: TranscriptBlockKindEnum::UserMessage,
            runId: self::SESSION_ID,
            seq: 1,
            text: 'first',
        );
        $assistant = new TranscriptBlock(
            id: 'assistant-1',
            kind: TranscriptBlockKindEnum::AssistantMessage,
            runId: self::SESSION_ID,
            seq: 2,
            text: 'second',
        );
        $transcript->setBlocks([$user, $assistant]);
        $this->paint($tui);

        $before = $transcript->all();
        $this->assertCount(2, $before);
        $userWrapper = $before[0];
        $assistantWrapper = $before[1];
        $this->assertInstanceOf(StreamingMarkdownTranscriptWidget::class, $userWrapper);
        $this->assertInstanceOf(StreamingMarkdownTranscriptWidget::class, $assistantWrapper);

        $extra = new TranscriptBlock(
            id: 'assistant-2',
            kind: TranscriptBlockKindEnum::AssistantMessage,
            runId: self::SESSION_ID,
            seq: 3,
            text: 'third',
        );
        $transcript->setBlocks([$user, $assistant, $extra]);
        $this->paint($tui);
        $afterAppend = $transcript->all();
        $this->assertCount(3, $afterAppend);
        $this->assertSame($userWrapper, $afterAppend[0], 'Existing user wrapper must survive tail append');
        $this->assertSame($assistantWrapper, $afterAppend[1], 'Existing assistant wrapper must survive tail append');
        $this->assertNotSame($assistantWrapper, $afterAppend[2]);
        $this->assertInstanceOf(StreamingMarkdownTranscriptWidget::class, $afterAppend[2]);

        $transcript->setBlocks([$user, $extra]);
        $this->paint($tui);
        $afterRemove = $transcript->all();
        // Removing the middle assistant leaves user + later assistant; relative survivor order
        // is preserved so granular path can drop the middle node without whole-subtree rebuild.
        $this->assertCount(2, $afterRemove);
        $this->assertSame($userWrapper, $afterRemove[0], 'User wrapper must survive middle removal');
        $this->assertSame($afterAppend[2], $afterRemove[1], 'Tail-appended wrapper must survive middle removal');
        $this->assertNotContains($assistantWrapper, $afterRemove, 'Removed assistant wrapper must be detached');
    }

    #[Test]
    public function testTailStreamKeepsHistoricalSemanticIdentityWithoutTestOnlyPatchApi(): void
    {
        // Thesis: ordinary tail streaming updates must not rebuild finalized historical
        // semantic wrappers or their Markdown content instances. Patch scope is asserted
        // on TranscriptVisualProjector (production contract), not a test-only mount API.
        [$transcript, $tui] = $this->attachedTranscript();

        $history = new TranscriptBlock(
            id: 'history-user',
            kind: TranscriptBlockKindEnum::UserMessage,
            runId: self::SESSION_ID,
            seq: 1,
            text: 'finalized history that must not be rehashed',
        );
        $streaming = new TranscriptBlock(
            id: 'stream-assistant',
            kind: TranscriptBlockKindEnum::AssistantMessage,
            runId: self::SESSION_ID,
            seq: 2,
            text: 'partial',
            streaming: true,
        );
        $transcript->setBlocks([$history, $streaming]);
        $this->paint($tui);

        $children = $transcript->all();
        $this->assertCount(2, $children);
        $historyWrapper = $children[0];
        $streamWrapper = $children[1];
        $this->assertInstanceOf(StreamingMarkdownTranscriptWidget::class, $historyWrapper);
        $this->assertInstanceOf(StreamingMarkdownTranscriptWidget::class, $streamWrapper);
        $historyMarkdown = $this->streamingMarkdown($historyWrapper);
        $streamMarkdown = $this->streamingMarkdown($streamWrapper);
        $this->assertInstanceOf(MarkdownWidget::class, $historyMarkdown);
        $this->assertInstanceOf(MarkdownWidget::class, $streamMarkdown);
        $historyNode = $this->semanticNode($historyWrapper);
        $this->assertNotNull($historyNode);

        $streamed = $streaming->with(text: 'partial more tokens');
        // Same object identity for history; new object for streaming tail.
        $transcript->applyChangeSet(TranscriptChangeSet::incremental([$streamed]));
        $this->paint($tui);

        $after = $transcript->all();
        $this->assertCount(2, $after);
        $this->assertSame($historyWrapper, $after[0], 'Finalized history wrapper must keep identity on tail stream');
        $this->assertSame($streamWrapper, $after[1], 'Streaming wrapper must keep identity on tail stream');
        $this->assertSame($historyMarkdown, $this->streamingMarkdown($historyWrapper), 'Finalized history Markdown instance must not rebuild');
        $this->assertSame($streamMarkdown, $this->streamingMarkdown($streamWrapper), 'Streaming Markdown instance must mutate in place');
        $this->assertSame($historyNode, $this->semanticNode($historyWrapper), 'History visual node sources unchanged (object identity skip)');
        $this->assertSame($history, $this->semanticNode($historyWrapper)?->primary);
        $this->assertStringContainsString('partial more tokens', $streamMarkdown->getText());
    }

    #[Test]
    public function testMiddleGenericUpdateKeepsOrderAndMutatesTextInPlace(): void
    {
        // Thesis: mid-list KIND_GENERIC TextWidget content change must not append a fresh
        // widget at the end (order corruption). setText in place preserves sibling order.
        [$transcript, $tui] = $this->attachedTranscript();

        $user = new TranscriptBlock(
            id: 'user-1',
            kind: TranscriptBlockKindEnum::UserMessage,
            runId: self::SESSION_ID,
            seq: 1,
            text: 'prompt',
        );
        $error = new TranscriptBlock(
            id: 'error-mid',
            kind: TranscriptBlockKindEnum::Error,
            runId: self::SESSION_ID,
            seq: 2,
            text: 'first error text',
        );
        $assistant = new TranscriptBlock(
            id: 'assistant-tail',
            kind: TranscriptBlockKindEnum::AssistantMessage,
            runId: self::SESSION_ID,
            seq: 3,
            text: 'tail answer',
        );
        $transcript->setBlocks([$user, $error, $assistant]);
        $this->paint($tui);

        $before = $transcript->all();
        $this->assertCount(3, $before);
        $this->assertInstanceOf(StreamingMarkdownTranscriptWidget::class, $before[0]);
        $this->assertInstanceOf(TextWidget::class, $before[1], 'Error block mounts as native TextWidget');
        $this->assertInstanceOf(StreamingMarkdownTranscriptWidget::class, $before[2]);
        $errorWidget = $before[1];
        $this->assertInstanceOf(TextWidget::class, $errorWidget);
        $userWidget = $before[0];
        $assistantWidget = $before[2];

        $updatedError = $error->with(text: 'updated middle error');
        $transcript->applyChangeSet(TranscriptChangeSet::incremental([$updatedError]));
        $this->paint($tui);

        $after = $transcript->all();
        $this->assertCount(3, $after, 'Middle generic update must not change child count');
        $this->assertSame($userWidget, $after[0], 'Leading markdown identity preserved');
        $this->assertSame($errorWidget, $after[1], 'Middle TextWidget identity must be preserved (in-place setText)');
        $this->assertSame($assistantWidget, $after[2], 'Trailing markdown must stay after middle generic');
        $this->assertStringContainsString('updated middle error', $errorWidget->getText());
        $this->assertStringNotContainsString('first error text', $errorWidget->getText());

        // Production projector contract for pure generic content update is content-only.
        $projector = new TranscriptVisualProjector(displayState: new TranscriptDisplayState(compactGroups: false));
        $projector->replaceAll([$user, $error, $assistant]);
        $patch = $projector->applyChangeSet(TranscriptChangeSet::incremental([$updatedError]));
        $this->assertTrue($patch->isContentOnly());
        $this->assertNull($patch->order);
        $this->assertCount(1, $patch->upserts);
        $this->assertSame('error-mid', $patch->upserts[0]->key);
        $this->assertSame([], $patch->removals);
    }

    #[Test]
    public function testWrongKindOnStableKeyRecreatesSemanticWidget(): void
    {
        // Thesis: re-binding an existing stable key to a different visual kind must not
        // apply() the wrong kind onto the old widget (semantic apply() rejects it); the
        // mounted adapter must re-create the widget for the new kind and bind the node.
        // Key collision: a plain block id shaped like an exchange key maps to the same
        // stable key as a tool call carrying that tool_call_id.
        [$transcript, $tui] = $this->attachedTranscript();

        $user = new TranscriptBlock(
            id: 'exchange:race-1',
            kind: TranscriptBlockKindEnum::UserMessage,
            runId: self::SESSION_ID,
            seq: 1,
            text: 'prompt',
        );
        $transcript->setBlocks([$user]);
        $this->paint($tui);
        $before = $transcript->all();
        $this->assertCount(1, $before);
        $this->assertInstanceOf(StreamingMarkdownTranscriptWidget::class, $before[0]);

        $toolCall = new TranscriptBlock(
            id: 'tool-race-1',
            kind: TranscriptBlockKindEnum::ToolCall,
            runId: self::SESSION_ID,
            seq: 2,
            text: 'read',
            meta: [
                'tool_name' => 'read',
                'tool_call_id' => 'race-1',
                'arguments' => ['path' => './README.md'],
            ],
        );
        $transcript->setBlocks([$toolCall]);
        $this->paint($tui);

        $after = $transcript->all();
        $this->assertCount(1, $after, 'Wrong-kind replacement must keep one mounted child');
        $this->assertNotSame($before[0], $after[0], 'Wrong-kind stable key must re-create the widget, not reuse the old one');
        $this->assertInstanceOf(ToolExchangeTranscriptWidget::class, $after[0], 'Stable key re-bound to tool exchange must mount a tool-exchange widget');
        $this->assertSame(TranscriptVisualNode::KIND_TOOL_EXCHANGE, $this->semanticNode($after[0])?->kind, 'Re-created widget must receive its node data via the semantic apply contract');
    }

    public function testToolFailureHintAndRetryabilityRenderOnce(): void
    {
        $toolbox = new class implements ToolboxInterface {
            public function getTools(): array
            {
                return [];
            }

            public function execute(SymfonyToolCall $toolCall): SymfonyToolResult
            {
                throw new ToolCallException('Lookup failed', retryable: true, hint: 'Narrow the query');
            }
        };
        $executor = new ToolExecutor(resultStore: new ToolExecutionResultStore(), toolbox: $toolbox, contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(), clock: new MonotonicClock(), tracer: new RunTracer(new NullLogger()));
        $call = ToolCallBuilder::create('hint-call')->withToolName('lookup')->withArguments(['query' => 'x'])->withRunId(self::SESSION_ID)->build();
        $result = $executor->execute($call);
        $this->assertSame(['retryable' => true, 'hint' => 'Narrow the query'], array_intersect_key($result->details, ['retryable' => 0, 'hint' => 0]));

        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $message = new ExecuteToolCall(self::SESSION_ID, 1, 'step', 1, 'execute-hint', $call->toolCallId, $call->toolName, $call->arguments, 0);
        foreach ([
            new RunEvent(self::SESSION_ID, 1, 1, RunEventTypeEnum::ToolExecutionStart->value, ['tool_call_id' => $call->toolCallId, 'tool_name' => $call->toolName, 'arguments' => $call->arguments]),
            new RunEvent(self::SESSION_ID, 2, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload(ToolCallResultFactory::fromExecuteToolCallAndToolResult($message, $result))),
        ] as $event) {
            $runtimeEvent = $mapper->toRuntimeEvent($event);
            $this->assertNotNull($runtimeEvent);
            $projector->accept($runtimeEvent);
        }
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID, columns: 100, rows: 30, displayState: new TranscriptDisplayState(previewableBlocksExpanded: true));
        $harness->screen()->setWorkingVisible(false);
        $harness->screen()->setTranscriptBlocks($projector->blocks());
        $rendered = $harness->plainScreenText();

        $this->assertSame(1, substr_count($rendered, 'Lookup failed'));
        $this->assertSame(1, substr_count($rendered, 'Hint: Narrow the query'));
        $this->assertSame(1, substr_count($rendered, 'Retryable: yes'));
        $this->assertSame(1, substr_count($rendered, 'Narrow the query'), 'The typed hint must not render a second time.');
    }

    public function testResultBeforeCallUpdatesBothMountedOccurrences(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID, columns: 100, rows: 40);
        $result = new TranscriptBlock('result-first', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 1, 'Running…', [
            'tool_name' => 'bash', 'tool_call_id' => 'reordered-call', 'is_error' => false,
        ], true);
        $call = new TranscriptBlock('call-later', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 2, 'bash', [
            'tool_name' => 'bash', 'tool_call_id' => 'reordered-call', 'arguments' => ['command' => 'true'],
        ]);
        $harness->screen()->setTranscriptBlocks([$result, $call]);
        $harness->screen()->setWorkingVisible(false);
        $harness->plainScreenText();

        $mounted = new \ReflectionProperty($harness->screen(), 'transcriptWidget')->getValue($harness->screen());
        $this->assertInstanceOf(TranscriptMountedWidget::class, $mounted);
        $before = $mounted->all();
        $this->assertCount(2, $before);
        $this->assertSame($result, $this->semanticNode($before[0])?->primary);
        $this->assertSame($result, $this->semanticNode($before[1])?->secondary);

        $completed = $result->with(text: 'done', streaming: false, meta: [
            ...$result->meta, 'is_error' => true, 'duration_ms' => 1250,
        ]);
        $harness->screen()->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$completed]));
        $rendered = $harness->plainScreenText();

        $after = $mounted->all();
        $this->assertCount(2, $after);
        $this->assertSame($completed, $this->semanticNode($after[0])?->primary, 'Standalone result must receive text, streaming, error and timing changes.');
        $this->assertSame($completed, $this->semanticNode($after[1])?->secondary, 'Exchange must receive the same updated result.');
        $this->assertSame(2, substr_count($rendered, 'done'));
        $this->assertStringNotContainsString('Running…', $rendered);
    }

    public function testLongHistoryToolDeltasKeepNativeCardAndScreenIsolation(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID, columns: 100, rows: 24);
        $history = [];
        for ($i = 0; $i < 250; ++$i) {
            $history[] = new TranscriptBlock('retained-'.$i, TranscriptBlockKindEnum::AssistantMessage, self::SESSION_ID, $i + 1, 'retained history '.$i);
        }
        $call = new TranscriptBlock('call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 251, 'ignored argument text', [
            'tool_name' => 'read', 'tool_call_id' => 'visible-call', 'arguments' => ['path' => 'before.txt'],
        ], true);
        $result = new TranscriptBlock('result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 252, 'ignored progress', [
            'tool_name' => 'read', 'tool_call_id' => 'visible-call',
        ]);
        $harness->screen()->setTranscriptBlocks([...$history, $call, $result]);
        $harness->screen()->setWorkingVisible(false);
        $this->assertStringContainsString('before.txt', $harness->plainScreenText());

        $mounted = new \ReflectionProperty($harness->screen(), 'transcriptWidget')->getValue($harness->screen());
        $this->assertInstanceOf(TranscriptMountedWidget::class, $mounted);
        $wrappers = $mounted->all();
        $card = $wrappers[250];
        $this->assertInstanceOf(ToolExchangeTranscriptWidget::class, $card);
        $nativeCard = $card->all()[0];

        $other = new VirtualTuiHarness(sessionId: 'other-screen', columns: 100, rows: 24);
        $other->screen()->setTranscriptBlocks([new TranscriptBlock('call', TranscriptBlockKindEnum::ToolCall, 'other-screen', 1, 'read', [
            'tool_name' => 'read', 'tool_call_id' => 'visible-call', 'arguments' => ['path' => 'other-screen.txt'],
        ])]);
        $other->screen()->setWorkingVisible(false);

        for ($i = 0; $i < 20; ++$i) {
            $call = $call->with(text: 'argument chunk '.$i);
            $result = $result->with(text: 'progress chunk '.$i);
            $harness->screen()->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$call, $result]));
        }
        $this->assertSame($wrappers, $mounted->all(), 'Invisible changes retain every historical mounted wrapper');
        $this->assertSame($nativeCard, $card->all()[0], 'Invisible deltas must not rebuild the native card subtree');
        $this->assertSame($call, $this->semanticNode($card)?->primary);
        $this->assertSame($result, $this->semanticNode($card)?->secondary);
        $this->assertStringContainsString('before.txt', $harness->plainScreenText());
        $this->assertStringNotContainsString('progress chunk', $harness->plainScreenText());

        $call = $call->with(meta: [...$call->meta, 'arguments' => ['path' => 'after.txt']], streaming: false);
        $harness->screen()->applyTranscriptChangeSet(TranscriptChangeSet::incremental([$call]));
        $this->assertSame($card, $mounted->all()[250]);
        $this->assertNotSame($nativeCard, $card->all()[0], 'Visible arguments must rebuild the card, not suppress the event');
        $this->assertStringContainsString('after.txt', $harness->plainScreenText());
        $this->assertStringNotContainsString('before.txt', $harness->plainScreenText());
        $this->assertStringContainsString('other-screen.txt', $other->plainScreenText());
        $this->assertStringNotContainsString('after.txt', $other->plainScreenText());
    }

    /**
     * @return array{0: TranscriptMountedWidget, 1: Tui, 2: VirtualTerminal}
     */
    private function attachedTranscript(): array
    {
        $theme = new DefaultTheme(VirtualTuiHarness::defaultVirtualPalette());
        $terminal = new VirtualTerminal(columns: 100, rows: 40);
        $tui = new Tui(terminal: $terminal);
        $transcript = new TranscriptMountedWidget(theme: $theme, displayState: new TranscriptDisplayState(compactGroups: false));
        $tui->add($transcript);

        return [$transcript, $tui, $terminal];
    }

    private function paint(Tui $tui): void
    {
        $tui->requestRender(force: true);
        $tui->processRender();
    }

    /**
     * @return list<MarkdownWidget>
     */
    private function semanticNode(object $widget): ?TranscriptVisualNode
    {
        return (new \ReflectionProperty($widget, 'node'))->getValue($widget);
    }

    private function streamingMarkdown(StreamingMarkdownTranscriptWidget $widget): ?MarkdownWidget
    {
        $body = $widget->all()[0] ?? null;

        return $body instanceof MarkdownWidget ? $body : null;
    }

    private function findMarkdownWidgets(TranscriptMountedWidget $transcript): array
    {
        $found = [];
        foreach ($transcript->all() as $child) {
            if ($child instanceof StreamingMarkdownTranscriptWidget) {
                $md = $this->streamingMarkdown($child);
                if ($md instanceof MarkdownWidget) {
                    $found[] = $md;
                }
            }
        }

        return $found;
    }
}
