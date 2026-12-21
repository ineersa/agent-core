<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Screen;

use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\ToolCallResultFactory;
use Ineersa\AgentCore\Application\Handler\ToolExecutionResultStore;
use Ineersa\AgentCore\Application\Handler\ToolExecutor;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Tool\ToolResult;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\Builder\ToolCallBuilder;
use Ineersa\AgentCore\Tests\Support\PlatformCollaborators;
use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Config\TuiTranscriptPreviewsConfig;
use Ineersa\CodingAgent\Config\TuiTranscriptThinkingConfig;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\AssistantStreamProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\CancellationProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\CompactionProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ExtensionAgentJobFailedProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ModelNotificationProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\RunLifecycleProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ToolProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\UserMessageProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Tests\Support\McpResultMapperFixture;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\RawAwareToolCallArgumentResolver;
use Ineersa\CodingAgent\Tool\RegistryBackedToolbox;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\Tui\Command\SlashCommand;
use Ineersa\Tui\Command\TranscriptMessage;
use Ineersa\Tui\Listener\CompactCommandHandler;
use Ineersa\Tui\Listener\FooterStateSegmentProvider;
use Ineersa\Tui\Runtime\RunActivityStateEnum;
use Ineersa\Tui\Runtime\TuiRuntimeEventApplier;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use Ineersa\Tui\Transcript\TranscriptGlyphs;
use Ineersa\Tui\Transcript\TranscriptMountedWidget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\Toolbox\MapToolArgumentsDescriber;
use Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Ansi\AnsiUtils;

/**
 * Virtual product proof that {@see ChatScreen} → mounted
 * {@see TranscriptMountedWidget} renders transcript blocks
 * with correct glyph/prefix language through the live Symfony TUI tree.
 *
 * Test thesis: when ChatScreen receives transcript blocks of normal kinds
 * via setTranscriptBlocks(), the rendered screen output contains preserved
 * glyph/prefix characters and blocks appear in insertion order. This
 * exercises the real widget -> render -> ScreenBuffer pipeline without tmux.
 * Structural mounted-context / identity proofs live in
 * {@see TuiMountedTranscriptVirtualTest}.
 */
final class TuiTranscriptBlocksVirtualRenderTest extends TestCase
{
    private const string SESSION_ID = 'virtual-transcript-render';

    #[DataProvider('compactionRejectionSources')]
    public function testCancelledSessionCompactionShowsRequestRejectionAndConfirmedLifecycle(bool $controllerRejection): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new CancellationProjectionSubscriber());
        $dispatcher->addSubscriber(new CompactionProjectionSubscriber());
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $state = new TuiSessionState(self::SESSION_ID);
        $state->handle = new RunHandle(self::SESSION_ID);
        $applier = new TuiRuntimeEventApplier($projector, SubagentProgressSerializerTestSupport::denormalizer(), null);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer()), AttributeSerializerValidatorTestFactory::serializer());
        $harness = new VirtualTuiHarness(columns: 120, rows: 30, sessionId: self::SESSION_ID);
        $harness->screen()->setWorkingVisible(false);
        $client = $this->createMock(AgentSessionClient::class);
        $client->expects($this->exactly(2))->method('compact')->with(self::SESSION_ID, null);
        $client->expects($this->never())->method('send');
        $client->expects($this->never())->method('start');
        $handler = new CompactCommandHandler($client, $state);
        $command = new SlashCommand('compact', '', '/compact');

        $cancelled = $mapper->toRuntimeEvent(new RunEvent(self::SESSION_ID, 1, 1, 'agent_end', ['reason' => 'cancelled']));
        $this->assertNotNull($cancelled);
        $applier->apply($state, $cancelled);
        $state->applyTranscriptChangeSet($applier->drainProjectedChanges());
        $request = $handler->handle($command);
        $this->assertInstanceOf(TranscriptMessage::class, $request);
        $state->appendTranscriptBlock(new TranscriptBlock('local_request', TranscriptBlockKindEnum::System, self::SESSION_ID, 0, $request->text));
        $harness->screen()->setTranscriptBlocks($state->transcript);
        $this->assertStringContainsString('Compaction requested.', $harness->plainScreenText());
        $this->assertStringNotContainsString('Compacting conversation', $harness->plainScreenText());
        $this->assertSame(RunActivityStateEnum::Cancelled, $state->activity);
        $duplicate = $handler->handle($command);
        $this->assertInstanceOf(TranscriptMessage::class, $duplicate);
        $this->assertSame('Compaction already requested.', $duplicate->text);

        $rejected = $controllerRejection
            ? new RuntimeEvent('command.rejected', self::SESSION_ID, 0, [
                'commandId' => 'compact-request', 'commandType' => 'compact', 'reason' => 'Run is already cancelled.',
            ])
            : $mapper->toRuntimeEvent(new RunEvent(self::SESSION_ID, 2, 1, 'agent_command_rejected', [
                'kind' => 'compact', 'reason' => 'Run is already cancelled.',
            ]));
        $this->assertNotNull($rejected);
        $applier->apply($state, $rejected);
        $state->applyTranscriptChangeSet($applier->drainProjectedChanges());
        $harness->screen()->setTranscriptBlocks($state->transcript);
        $this->assertStringContainsString('Compaction request rejected: Run is already cancelled.', $harness->plainScreenText());
        $this->assertFalse($state->isCompacting);
        $this->assertSame(RunActivityStateEnum::Cancelled, $state->activity);

        $retry = $handler->handle($command);
        $this->assertInstanceOf(TranscriptMessage::class, $retry);
        $this->assertSame('Compaction requested.', $retry->text);
        $started = $mapper->toRuntimeEvent(new RunEvent(self::SESSION_ID, 3, 1, 'context_compaction_started', ['trigger' => 'manual']));
        $this->assertNotNull($started);
        $applier->apply($state, $started);
        $state->applyTranscriptChangeSet($applier->drainProjectedChanges());
        $harness->screen()->setTranscriptBlocks($state->transcript);
        $this->assertStringContainsString('Compacting conversation', $harness->plainScreenText());
        $this->assertSame(RunActivityStateEnum::Compacting, $state->activity);

        $completed = $mapper->toRuntimeEvent(new RunEvent(self::SESSION_ID, 4, 1, 'context_compacted', []));
        $this->assertNotNull($completed);
        $applier->apply($state, $completed);
        $state->applyTranscriptChangeSet($applier->drainProjectedChanges());
        $harness->screen()->setTranscriptBlocks($state->transcript);
        $this->assertStringContainsString('Conversation compacted.', $harness->plainScreenText());
        $this->assertStringNotContainsString('Compacting conversation', $harness->plainScreenText());
        $this->assertFalse($state->isCompacting);
        $this->assertSame(RunActivityStateEnum::Completed, $state->activity);
    }

    /** @return iterable<string, array{bool}> */
    public static function compactionRejectionSources(): iterable
    {
        yield 'canonical owner rejection' => [false];
        yield 'transient controller rejection' => [true];
    }

    #[DataProvider('childCacheDisplays')]
    public function testChildCacheReuseAppearsWhileRunningInLiveViewAndAfterCompletion(string $tool, ?float $percentage): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $state = new TuiSessionState(self::SESSION_ID);
        $applier = new TuiRuntimeEventApplier($projector, SubagentProgressSerializerTestSupport::denormalizer(), null);
        $harness = new VirtualTuiHarness(columns: 120, rows: 30, sessionId: self::SESSION_ID);
        $harness->screen()->setFooterSegments((new FooterStateSegmentProvider($state))->getSegments(...));
        $harness->screen()->setWorkingVisible(false);
        $child = [
            'agent_name' => 'worker', 'artifact_id' => 'agent_cache', 'agent_run_id' => 'child-cache',
            'task_summary' => 'Inspect cache reuse', 'model' => 'test/model', 'reasoning' => 'medium',
            'input_tokens' => 100, 'cache_read_hit_percentage' => $percentage,
        ];
        $applier->apply($state, new RuntimeEvent(type: 'tool_execution.started', runId: self::SESSION_ID, seq: 1,
            payload: ['tool_call_id' => 'cache-call', 'tool_name' => $tool]));

        $progress = $child + ['status' => 'running'];
        $applier->apply($state, new RuntimeEvent(type: 'tool_execution.output_delta', runId: self::SESSION_ID, seq: 2,
            payload: ['tool_call_id' => 'cache-call', 'tool_name' => $tool, 'delta' => '', 'subagent_progress' => $progress]));
        $harness->screen()->setTranscriptBlocks($projector->blocks());
        $running = $harness->plainScreenText();
        $this->assertStringContainsString('worker', $running);
        $label = null === $percentage ? null : \sprintf('↻ %.0f%%', $percentage);
        if (null === $label) {
            $this->assertStringNotContainsString('↻', $running);
        } else {
            $this->assertStringContainsString($label, $running);
        }

        $selected = $state->subagentLiveCatalog->findByArtifactId('agent_cache');
        $this->assertNotNull($selected);
        $state->subagentLiveView->enter($selected);
        $harness->screen()->setTranscriptBlocks([]);
        $harness->screen()->refreshFooter();
        $live = $harness->plainScreenText();
        $this->assertStringContainsString('agents-live', $live);
        if (null === $label) {
            $this->assertStringNotContainsString('↻', $live);
        } else {
            $this->assertStringContainsString($label, $live);
        }

        $state->subagentLiveView->exit();
        $progress['status'] = 'completed';
        $applier->apply($state, new RuntimeEvent(type: 'tool_execution.output_delta', runId: self::SESSION_ID, seq: 3,
            payload: ['tool_call_id' => 'cache-call', 'tool_name' => $tool, 'delta' => '', 'subagent_progress' => $progress]));
        $applier->apply($state, new RuntimeEvent(type: 'tool_execution.completed', runId: self::SESSION_ID, seq: 4,
            payload: ['tool_call_id' => 'cache-call', 'tool_name' => $tool, 'result' => 'Child finished']));
        $harness->screen()->setTranscriptBlocks($projector->blocks());
        $harness->screen()->refreshFooter();
        $completed = $harness->plainScreenText();
        $this->assertStringContainsString('completed', $completed);
        if (null === $label) {
            $this->assertStringNotContainsString('↻', $completed);
        } else {
            $this->assertStringContainsString($label, $completed);
        }
    }

    /** @return iterable<string, array{string, ?float}> */
    public static function childCacheDisplays(): iterable
    {
        yield 'fork' => ['fork', 93.0];
        yield 'uncached subagent' => ['subagent', 0.0];
        yield 'unreported telemetry' => ['subagent', null];
    }

    #[DataProvider('contextWidths')]
    public function testIndependentChildContextUsageSurvivesCompletion(int $columns): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $state = new TuiSessionState(self::SESSION_ID);
        $applier = new TuiRuntimeEventApplier($projector, SubagentProgressSerializerTestSupport::denormalizer(), null);
        $harness = new VirtualTuiHarness(columns: $columns, rows: 50, sessionId: self::SESSION_ID);
        $harness->screen()->setWorkingVisible(false);
        $child = static fn (int $index, int $latest, int $window): array => [
            'status' => 'running', 'agent_name' => 'worker-'.$index,
            'artifact_id' => 'agent_ctx_'.$index, 'agent_run_id' => 'child-ctx-'.$index,
            'task_summary' => 'Inspect context', 'model' => 'test/model', 'reasoning' => 'medium',
            'input_tokens' => 9_100_000, 'total_tokens' => 9_100_000,
            'latest_input_tokens' => $latest, 'context_window' => $window,
            'cache_read_hit_percentage' => 98, 'recent_tools' => ['read'],
        ];
        $progress = [$child(1, 196_900, 200_000), $child(2, 40_000, 80_000), $child(3, 0, 200_000)];
        $seq = 0;
        foreach ($progress as $index => $row) {
            $applier->apply($state, new RuntimeEvent(type: 'tool_execution.started', runId: self::SESSION_ID, seq: ++$seq,
                payload: ['tool_call_id' => 'ctx-call-'.$index, 'tool_name' => 'subagent']));
            $applier->apply($state, new RuntimeEvent(type: 'tool_execution.output_delta', runId: self::SESSION_ID, seq: ++$seq,
                payload: ['tool_call_id' => 'ctx-call-'.$index, 'tool_name' => 'subagent', 'delta' => '', 'subagent_progress' => $row]));
        }
        $harness->screen()->setTranscriptBlocks($projector->blocks());
        $running = $harness->plainScreenText();
        $this->assertStringContainsString('worker-1 [running]', $running);
        $this->assertStringContainsString('CTX 98% 196.9k/200.0k', $running);
        $this->assertStringContainsString('CTX 50% 40.0k/80.0k', $running);
        $this->assertSame(2, substr_count($running, 'CTX '), 'Missing latest usage must not fall back to cumulative input.');
        $this->assertStringContainsString('↻ 98%', $running);
        $this->assertStringContainsString('9.1M tok', $running);
        $this->assertStringContainsString('› read', $running);
        $this->assertStringContainsString('Task Inspect context', $running);

        foreach ($progress as $index => $row) {
            $row['status'] = 'completed';
            $applier->apply($state, new RuntimeEvent(type: 'tool_execution.output_delta', runId: self::SESSION_ID, seq: ++$seq,
                payload: ['tool_call_id' => 'ctx-call-'.$index, 'tool_name' => 'subagent', 'delta' => '', 'subagent_progress' => $row]));
            $applier->apply($state, new RuntimeEvent(type: 'tool_execution.completed', runId: self::SESSION_ID, seq: ++$seq,
                payload: ['tool_call_id' => 'ctx-call-'.$index, 'tool_name' => 'subagent', 'result' => 'Child finished']));
        }
        $harness->screen()->setTranscriptBlocks($projector->blocks());
        $completed = $harness->plainScreenText();
        $this->assertStringContainsString('worker-1 [completed]', $completed);
        $this->assertStringContainsString('CTX 98% 196.9k/200.0k', $completed);
        $this->assertStringContainsString('CTX 50% 40.0k/80.0k', $completed);
        $this->assertSame(2, substr_count($completed, 'CTX '));
        $this->assertStringContainsString('↻ 98%', $completed);
    }

    /** @return iterable<string, array{int}> */
    public static function contextWidths(): iterable
    {
        yield 'narrow card' => [80];
        yield 'wide card' => [120];
    }

    #[Test]
    public function testTurnSeparatorAppearsBeforeLaterUserMessage(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'u1',
                kind: TranscriptBlockKindEnum::UserMessage,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'first prompt',
            ),
            new TranscriptBlock(
                id: 'a1',
                kind: TranscriptBlockKindEnum::AssistantMessage,
                runId: self::SESSION_ID,
                seq: 2,
                text: 'first response',
            ),
            new TranscriptBlock(
                id: 'u2',
                kind: TranscriptBlockKindEnum::UserMessage,
                runId: self::SESSION_ID,
                seq: 3,
                text: 'second prompt',
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();
        $separator = str_repeat(TranscriptGlyphs::TURN_SEPARATOR_CHAR, 80);

        $this->assertStringContainsString($separator, $text, 'User-turn separator missing before later user message');
        $this->assertLessThan(strpos($text, 'second prompt'), strpos($text, $separator), 'Separator should appear before the later user message');
    }

    #[Test]
    public function testToolResultTextUsesSuccessAndErrorThemeColors(): void
    {
        $palette = new ThemePalette('virtual-tool-results', [
            ThemeColorEnum::ToolOutput->value => '#39ff14',
            ThemeColorEnum::Error->value => '#ff3366',
            ThemeColorEnum::BorderAccent->value => '#00ffff',
            ThemeColorEnum::Text->value => '',
        ]);
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID, palette: $palette);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tr-success',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'successful tool output',
                meta: [
                    'tool_name' => 'bash',
                    'result' => 'successful tool output',
                    'is_error' => false,
                ],
            ),
            new TranscriptBlock(
                id: 'tr-subagent-failed',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 2,
                text: 'subagent failed before progress',
                meta: [
                    'tool_name' => 'subagent',
                    'result' => 'subagent failed before progress',
                    'is_error' => true,
                ],
            ),
            new TranscriptBlock(
                id: 'tr-resume-failed',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 3,
                text: 'agent_resume failed visibly',
                meta: [
                    'tool_name' => 'agent_resume',
                    'result' => 'agent_resume failed visibly',
                    'is_error' => true,
                    'subagent_progress' => new SubagentProgressSnapshotDTO(
                        status: 'running',
                        agentName: 'worker',
                        artifactId: 'artifact-1',
                        agentRunId: 'child-run-1',
                        taskSummary: 'Resume the child task',
                        model: 'test/model',
                        reasoning: 'medium',
                    ),
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $ansi = $harness->ansiOutput();
        $plain = $harness->plainScreenText();

        $this->assertStringContainsString('successful tool output', $plain);
        $this->assertStringContainsString('subagent failed before progress', $plain);
        $this->assertStringContainsString('agent_resume failed visibly', $plain);
        $this->assertMatchesRegularExpression(
            '/\x1b\[38;2;57;255;20m\s*successful tool output/',
            $ansi,
            'Successful tool result text must use ToolOutput color',
        );
        $this->assertMatchesRegularExpression(
            '/\x1b\[38;2;255;51;102msubagent failed before progress/',
            $ansi,
            'Failed subagent fallback result text must use Error color',
        );
        $this->assertMatchesRegularExpression(
            '/\x1b\[38;2;255;51;102m\s*agent_resume failed visibly/',
            $ansi,
            'Failed agent_resume result text must use Error color even with stale running progress',
        );
        $this->assertDoesNotMatchRegularExpression(
            '/\x1b\[38;2;255;51;102m\s*successful tool output/',
            $ansi,
            'Successful tool result text must not use Error color',
        );
    }

    #[DataProvider('toolExecutionOutcomes')]
    public function testToolExecutionOutcomeColorsProjectedExchange(bool $fails, bool $expanded): void
    {
        $handler = new class($fails) {
            public function __construct(private readonly bool $fails)
            {
            }

            public function __invoke(array $arguments): string
            {
                if ($this->fails) {
                    throw new \RuntimeException('Selected extension "MissingExt" is not in extensions.enabled (Bearer sk-secret-token)');
                }

                // Successful result text must remain successful even if it looks like a failure label.
                return 'Selected extension "MissingExt" is not in extensions.enabled (Bearer sk-secret-token)';
            }
        };
        $registry = new ToolRegistry();
        $registry->registerTool(name: 'bash', description: 'Test command', parametersJsonSchema: [], handler: $handler, promptLine: 'bash');
        $executor = new ToolExecutor(
            resultStore: new ToolExecutionResultStore(),
            toolbox: new RegistryBackedToolbox(
                $registry,
                new RawAwareToolCallArgumentResolver(new ToolCallArgumentResolver()),
                new Factory(new MapToolArgumentsDescriber()),
            ),
            contextAccessor: new StackToolExecutionContextAccessor(),
            toolSetResolver: PlatformCollaborators::toolSetResolver(),
            clock: new MonotonicClock(),
            tracer: new RunTracer(new NullLogger()),
        );
        $call = ToolCallBuilder::create('bash-call')
            ->withToolName('bash')
            ->withArguments(['command' => 'castor test', 'timeout' => 300])
            ->withRunId(self::SESSION_ID)
            ->build();
        $result = $executor->execute($call);
        $message = new ExecuteToolCall(self::SESSION_ID, 1, 'step-1', 1, 'execute-bash', $call->toolCallId, $call->toolName, $call->arguments, 0);
        $codec = new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer());
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, AttributeSerializerValidatorTestFactory::serializer());
        $events = [
            new RunEvent(self::SESSION_ID, 1, 1, RunEventTypeEnum::ToolExecutionStart->value, [
                'tool_call_id' => $call->toolCallId,
                'tool_name' => $call->toolName,
                'arguments' => $call->arguments,
            ], new \DateTimeImmutable('2025-04-10 10:20:30', \IntlTimeZone::createDefault()->toDateTimeZone())),
            new RunEvent(self::SESSION_ID, 2, 1, RunEventTypeEnum::ToolExecutionEnd->value,
                $codec->toEventPayload(ToolCallResultFactory::fromExecuteToolCallAndToolResult($message, $result)), new \DateTimeImmutable('2025-04-10 10:20:32', \IntlTimeZone::createDefault()->toDateTimeZone())),
        ];
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $palette = new ThemePalette('execution-result', [
            ThemeColorEnum::ToolOutput->value => '#39ff14',
            ThemeColorEnum::Error->value => '#ff3366',
            ThemeColorEnum::Text->value => '',
        ]);

        // The same canonical events must render correctly live and after replay.
        foreach (['live', 'replay'] as $phase) {
            $projector->reset();
            $harness = new VirtualTuiHarness(
                sessionId: self::SESSION_ID,
                palette: $palette,
                displayState: new TranscriptDisplayState(previewableBlocksExpanded: $expanded, compactGroups: false),
            );
            $harness->screen()->setWorkingVisible(false);
            foreach ($events as $event) {
                $runtimeEvent = $mapper->toRuntimeEvent($event);
                $this->assertNotNull($runtimeEvent);
                $projector->accept($runtimeEvent);
                if ('live' === $phase) {
                    $harness->screen()->setTranscriptBlocks($projector->blocks());
                    $harness->render();
                }
            }
            $harness->screen()->setTranscriptBlocks($projector->blocks());
            $plain = $harness->plainScreenText();
            $this->assertStringContainsString('2025-04-10 10:20:30', $plain);
            $ansi = $harness->ansiOutput();
            $this->assertStringContainsString(
                $fails
                    ? 'RuntimeException: Selected extension "MissingExt" is not in extensions.enabled (bearer <redacted>'
                    : 'Selected extension "MissingExt" is not in extensions.enabled (Bearer sk-secret-token)',
                $plain,
            );
            if ($fails) {
                $this->assertStringNotContainsString('sk-secret-token', $plain);
            }
            $this->assertMatchesRegularExpression(
                $fails
                    ? '/\x1b\[38;2;255;51;102m\s*RuntimeException: Selected extension "MissingExt" is not in extensions.enabled \(bearer <redacted>\)?/'
                    : '/\x1b\[38;2;57;255;20m\s*Selected extension "MissingExt" is not in extensions.enabled \(Bearer sk-secret-token\)/',
                $ansi,
                $phase.' result must use the outcome color, not classify the text',
            );
        }
    }

    #[DataProvider('canonicalToolResults')]
    public function testCanonicalToolResultsRenderWithoutScriptData(ToolResult $result, array $visible, bool $progress = false, bool $expanded = true, array $hidden = []): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $projector->accept(new RuntimeEvent('tool_execution.started', self::SESSION_ID, 1, ['tool_call_id' => 'call', 'tool_name' => $result->toolName, 'started_at' => new \DateTimeImmutable('2025-01-01 11:22:33', \IntlTimeZone::createDefault()->toDateTimeZone())->format(\DATE_ATOM)]));
        if ($progress) {
            $projector->accept(new RuntimeEvent('tool_execution.output_delta', self::SESSION_ID, 2, [
                'tool_call_id' => 'call',
                'subagent_progress' => [
                    'status' => 'failed', 'agent_name' => 'scout', 'artifact_id' => 'agent_failed',
                    'agent_run_id' => 'child', 'task_summary' => 'inspect', 'model' => 'test/model', 'reasoning' => 'low',
                ],
            ]));
        }
        $message = new ExecuteToolCall(self::SESSION_ID, 1, 'step', 1, 'key', 'call', $result->toolName, [], 0);
        $type = true === ($result->details['backgrounded'] ?? false) ? RunEventTypeEnum::ToolCallAcknowledged : RunEventTypeEnum::ToolExecutionEnd;
        $event = $mapper->toRuntimeEvent(new RunEvent(self::SESSION_ID, 3, 1, $type->value,
            $codec->toEventPayload(ToolCallResultFactory::fromExecuteToolCallAndToolResult($message, $result))));
        $this->assertNotNull($event);
        $this->assertArrayNotHasKey('structuredContent', $event->payload);
        $projector->accept($event);
        $harness = new VirtualTuiHarness(rows: 40, columns: 150, sessionId: self::SESSION_ID, displayState: new TranscriptDisplayState(previewableBlocksExpanded: $expanded, compactGroups: false));
        $harness->screen()->setWorkingVisible(false);
        $harness->screen()->setTranscriptBlocks($projector->blocks());
        $screen = $harness->plainScreenText();
        foreach ($visible as $text) {
            $this->assertSame(1, substr_count($screen, $text), $text.' must render once');
        }
        foreach ($hidden as $text) {
            $this->assertStringNotContainsString($text, $screen);
        }
        $this->assertStringNotContainsString('secret_script_data', $screen);
    }

    public static function canonicalToolResults(): iterable
    {
        $ref = ['type' => 'image_ref', 'path' => '/archive/a.png', 'media_type' => 'image/png', 'width' => 2, 'height' => 3, 'bytes' => 75];
        $oldImage = ['type' => 'view_image', ...array_diff_key($ref, ['type' => true]), 'processed_dimensions' => false, 'attachment_refs' => [$ref]];
        yield 'canonical archived view image' => [new ToolResult('call', 'view_image', [
            ['type' => 'text', 'text' => json_encode($oldImage, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)],
        ], details: ['raw_result' => $oldImage]), ['{"type":"view_image","path":"/archive/a.png"', 'media: image/png', 'size: 2x3']];
        $handoff = implode("\n", array_map(static fn (int $line): string => 'Handoff detail line '.$line.'!', range(1, 12)));
        $summary = "Subagent scout completed.\nArtifact: agent_done";
        $result = new ToolResult('call', 'agent_resume', [['type' => 'text', 'text' => $summary."\n\nHandoff:\n\n".$handoff]],
            details: ['handoff_markdown' => $handoff, 'handoff_summary' => $summary]);
        yield 'collapsed handoff hides canonical duplicate' => [$result, ['Artifact: agent_done', 'Handoff detail line 1!'], false, false, ['Handoff detail line 12!', 'Handoff:']];
        yield 'expanded handoff hides canonical duplicate' => [$result, ['Handoff detail line 12!'], false, true, ['Handoff:']];
        foreach ([false, true] as $hasTail) {
            $notice = 'Saved full output: /retained/bash.log';
            $tail = 'unique bash tail';
            $result = new ToolResult('call', 'bash', [['type' => 'text', 'text' => $notice.($hasTail ? "\n\n".$tail : '')]],
                details: ['retained_log' => ['path' => '/retained/bash.log', 'tail' => $tail, 'exit_code' => 0, ...$hasTail ? [] : ['expanded_tail' => $tail]]]);
            yield 'expanded retained log '.(int) $hasTail => [$result, [$notice, $tail]];
            yield 'collapsed retained log '.(int) $hasTail => [$result, ['Retained log (Ctrl+O)', $tail], false, false, [$notice]];
        }
        yield 'empty success' => [new ToolResult('call', 'custom_tool', []), ['custom_tool completed']];
        $taskList = new ToolResult('call', 'task_list', [], structuredContent: [
            'tasks' => [['number' => 1, 'title' => 'Inspect queue']],
        ]);
        yield 'collapsed structured-only task list' => [$taskList, ['tasks:', 'number: 1'], false, false, ['task_list completed']];
        yield 'expanded structured-only task list' => [$taskList, ['tasks:', 'number: 1', 'Inspect queue'], false, true, ['task_list completed']];
        yield 'subagent failure with progress' => [new ToolResult('call', 'subagent', [
            ['type' => 'text', 'text' => "Subagent scout failed: original worker failure\nArtifact: agent_failed"],
        ], structuredContent: ['status' => 'failed', 'message' => 'secret_script_data', 'handoff' => null]), ['scout [failed]', 'original worker failure'], true];
        yield 'background acknowledgment' => [new ToolResult('call', 'bash', [
            ['type' => 'text', 'text' => "Command moved to background.\nPID: 42\n\nYou will be notified when the process finishes."],
        ], ['backgrounded' => true], structuredContent: ['state' => 'backgrounded', 'pid' => 42]), ['bash · backgrounded · 2025-01-01 11:22:33', 'PID: 42']];
        yield 'old detail-less result' => [new ToolResult('call', 'custom_tool', [['type' => 'text', 'text' => 'Original archived text']]), ['Original archived text']];
    }

    public function testMappedMcpAttachmentsRenderWithCanonicalText(): void
    {
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aB1kAAAAASUVORK5CYII=';
        $tmp = TestDirectoryIsolation::createOsTempDir('virtual-mcp');
        try {
            $store = $this->createStub(ToolPayloadStoreInterface::class);
            $store->method('saveAttachment')->willReturnCallback(static function (string $run, string $owner, callable $write, string $extension) use ($tmp): string {
                $path = $tmp.'/saved.'.$extension;
                $handle = fopen($path, 'xb');
                if (false === $handle) {
                    throw new \RuntimeException('Unable to write the test attachment.');
                }
                try {
                    $write($handle);
                } finally {
                    fclose($handle);
                }

                return $path;
            });
            $result = McpResultMapperFixture::create($store)->map([
                'content' => [
                    ['type' => 'text', 'text' => 'Original MCP text'],
                    ['type' => 'image', 'data' => $png, 'mimeType' => 'image/png'],
                    ['type' => 'resource', 'resource' => ['uri' => 'file:///blob', 'blob' => base64_encode("\xffblob")]],
                ],
                'isError' => false,
                'structuredContent' => ['secret_script_data' => true],
            ], new ToolContext(self::SESSION_ID, 1, 'call', 'mcp_fixture', new NullCancellationToken(), null));
            $this->testCanonicalToolResultsRenderWithoutScriptData($result, ['Original MCP text', 'media: image/png', 'size: 1x1', 'media: application/octet-stream']);
            $this->testCanonicalToolResultsRenderWithoutScriptData($result, ['Original MCP text'], expanded: false);
        } finally {
            TestDirectoryIsolation::removeDirectory($tmp);
        }
    }

    public static function toolExecutionOutcomes(): iterable
    {
        yield 'failed collapsed' => [true, false];
        yield 'successful collapsed' => [false, false];
    }

    #[Test]
    public function testThinkingBlockShowsThinkingGlyph(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'th',
                kind: TranscriptBlockKindEnum::AssistantThinking,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'reasoning step 1',
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('⋯', $text, 'Thinking glyph missing');
        $this->assertStringContainsString('reasoning step 1', $text, 'Thinking text missing');
    }

    #[Test]
    public function testRepeatedThinkingSegmentsRemainVisibleWhileStreamingAndAfterCompletion(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new AssistantStreamProjectionSubscriber());
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $blockId = self::SESSION_ID.'_step-1_thinking';
        $accept = static function (string $type, array $payload) use ($projector): void {
            $projector->accept(new RuntimeEvent($type, self::SESSION_ID, 0, $payload));
        };

        $accept('assistant.thinking_started', ['step_id' => 'step-1', 'block_id' => $blockId]);
        $accept('assistant.thinking_delta', ['block_id' => $blockId, 'thinking' => "First reasoning summary.\n"]);
        $accept('assistant.thinking_completed', [
            'block_id' => $blockId,
            'thinking' => "First reasoning summary.\n",
        ]);
        $accept('assistant.thinking_started', ['step_id' => 'step-1', 'block_id' => $blockId]);
        $accept('assistant.thinking_delta', ['block_id' => $blockId, 'thinking' => 'Second reasoning summary.']);

        $streamingHarness = new VirtualTuiHarness(sessionId: self::SESSION_ID.'-streaming');
        $streamingHarness->screen()->setTranscriptBlocks($projector->blocks());
        $streamingHarness->screen()->setWorkingVisible(false);
        $streamingText = $streamingHarness->plainScreenText();
        $this->assertStringContainsString('First reasoning summary.', $streamingText);
        $this->assertStringContainsString('Second reasoning summary.', $streamingText);

        $accept('assistant.thinking_completed', [
            'block_id' => $blockId,
            'thinking' => "First reasoning summary.\nSecond reasoning summary.",
        ]);

        $completedHarness = new VirtualTuiHarness(sessionId: self::SESSION_ID.'-completed');
        $completedHarness->screen()->setTranscriptBlocks($projector->blocks());
        $completedHarness->screen()->setWorkingVisible(false);
        $completedText = $completedHarness->plainScreenText();
        $this->assertStringContainsString('First reasoning summary.', $completedText);
        $this->assertStringContainsString('Second reasoning summary.', $completedText);
        $this->assertCount(1, $projector->blocks());
        $this->assertFalse($projector->blocks()[0]->streaming);
    }

    #[Test]
    public function testErrorBlockShowsErrorGlyph(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'err',
                kind: TranscriptBlockKindEnum::Error,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'something went wrong',
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('✕', $text, 'Error glyph missing');
        $this->assertStringContainsString('something went wrong', $text, 'Error text missing');
    }

    #[Test]
    public function testExtensionAgentFailureRendersUnderlyingError(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ExtensionAgentJobFailedProjectionSubscriber());
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $projector->accept(new RuntimeEvent(
            type: RuntimeEventTypeEnum::ExtensionAgentJobFailed->value,
            runId: self::SESSION_ID,
            seq: 0,
            payload: [
                'message' => '[usage_limit_reached/insufficient_quota]: You have no credits left.',
                'reason' => 'retry_exhausted',
                'handler_id' => 'observational_memory.observe_boundary',
                'job_id' => 'job-usage-limit',
                'retry_count' => 1,
                'attempts' => 2,
            ],
        ));

        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks($projector->blocks());
        $harness->screen()->setWorkingVisible(false);
        $text = $harness->plainScreenText();

        $this->assertStringContainsString('✕', $text);
        $this->assertStringContainsString('[usage_limit_reached/insufficient_quota]: You have no credits left.', $text);
    }

    #[Test]
    public function testEmptyThinkingShowsFallbackText(): void
    {
        // When thinking is visible but text is empty, displayTextFor()
        // returns '[thinking]' as a content fallback.
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'th',
                kind: TranscriptBlockKindEnum::AssistantThinking,
                runId: self::SESSION_ID,
                seq: 1,
                text: '',
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('[thinking]', $text, 'Empty thinking fallback missing');
        $this->assertStringContainsString('⋯', $text, 'Thinking glyph missing');
    }

    #[Test]
    public function testSystemBlockRendersSeverityGlyph(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'sys',
                kind: TranscriptBlockKindEnum::System,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'info note',
                meta: ['severity' => 'info'],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('ℹ', $text, 'System info glyph missing');
        $this->assertStringContainsString('info note', $text, 'System text missing');
    }

    /**
     * Test thesis: a provenance-marked system_reminder user.message_submitted
     * with exact complete wrapper projects through UserMessageProjectionSubscriber
     * and renders as a one-row automatic reminder, not ordinary ❯ Markdown user text.
     */
    #[Test]
    public function testSystemReminderUserMessageRendersAsAutomaticMessage(): void
    {
        $inner = 'Context is nearly exhausted. Finish now with a concise final answer.';
        $wrapped = "<system-reminder>\n{$inner}\n</system-reminder>";

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new UserMessageProjectionSubscriber());
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $projector->accept(new RuntimeEvent(
            type: 'user.message_submitted',
            runId: self::SESSION_ID,
            seq: 1,
            payload: [
                'message_id' => 'reminder-virtual-1',
                'text' => $wrapped,
                'metadata' => ['system_reminder' => true],
            ],
        ));

        $blocks = $projector->blocks();
        $this->assertCount(1, $blocks);
        $this->assertSame(TranscriptBlockKindEnum::System, $blocks[0]->kind);

        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks($blocks);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('ℹ System reminder: '.$inner.' Ctrl+O', $text, 'Automatic reminder preview missing');
        $this->assertStringNotContainsString('❯', $text, 'User glyph must not appear for system-reminder');
        $this->assertStringNotContainsString('<system-reminder>', $text, 'Opening wrapper tag must not render');
        $this->assertStringNotContainsString('</system-reminder>', $text, 'Closing wrapper tag must not render');
    }

    /**
     * Test thesis: repeated late-hook model.notification events that share one
     * content-stable notification id still each appear in chronological TUI
     * order with their distinct saved paths.
     */
    #[Test]
    public function testRepeatedOutputCapNotificationsRemainVisibleChronologically(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(
            new SubagentProgressDisplayFormatter(),
            SubagentProgressSerializerTestSupport::denormalizer(),
        ));
        $dispatcher->addSubscriber(new ModelNotificationProjectionSubscriber(
            AttributeSerializerValidatorTestFactory::denormalizer(),
        ));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());

        $projector->accept(new RuntimeEvent(
            type: 'tool_execution.completed',
            runId: self::SESSION_ID,
            seq: 1,
            payload: [
                'tool_call_id' => 'call-visible-cap',
                'tool_name' => 'agent_resume',
                'result' => 'oversized handoff body the model no longer keeps inline',
            ],
        ));

        $sharedId = 'stable-visible-cap-id';
        $projector->accept(new RuntimeEvent(
            type: 'model.notification',
            runId: self::SESSION_ID,
            seq: 2,
            payload: [
                'id' => $sharedId,
                'source' => 'output_cap',
                'kind' => 'output_capped',
                'severity' => 'warning',
                'delivery' => 'tool_result_replace',
                'text' => "[Output capped]\nSaved full output: /tmp/visible-cap-a.txt",
                'tool_call_id' => 'call-visible-cap',
                'tool_name' => 'agent_resume',
                'metadata' => ['saved_path' => '/tmp/visible-cap-a.txt'],
            ],
        ));
        $projector->accept(new RuntimeEvent(
            type: 'model.notification',
            runId: self::SESSION_ID,
            seq: 3,
            payload: [
                'id' => $sharedId,
                'source' => 'output_cap',
                'kind' => 'output_capped',
                'severity' => 'warning',
                'delivery' => 'tool_result_replace',
                'text' => "[Output capped]\nSaved full output: /tmp/visible-cap-b.txt",
                'tool_call_id' => 'call-visible-cap',
                'tool_name' => 'agent_resume',
                'metadata' => ['saved_path' => '/tmp/visible-cap-b.txt'],
            ],
        ));

        $blocks = $projector->blocks();
        $this->assertCount(3, $blocks);

        $harness = new VirtualTuiHarness(columns: 120, rows: 40, sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks($blocks);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();
        $pathAPos = mb_strpos($text, '/tmp/visible-cap-a.txt');
        $pathBPos = mb_strpos($text, '/tmp/visible-cap-b.txt');

        $this->assertNotFalse($pathAPos, 'First capped path missing from rendered transcript');
        $this->assertNotFalse($pathBPos, 'Second capped path missing from rendered transcript');
        $this->assertLessThan($pathBPos, $pathAPos, 'Repeated caps must remain chronological in the rendered transcript');
        $this->assertSame(2, substr_count($text, '[Output capped]'));
        $this->assertStringContainsString('agent_resume completed', $text);
        $this->assertStringContainsString('⚠', $text, 'Warning system glyph missing');
    }

    #[Test]
    public function testStreamingBlockShowsSuffix(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'str',
                kind: TranscriptBlockKindEnum::AssistantMessage,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'partial',
                streaming: true,
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('partial', $text, 'Streaming block text missing');
        $this->assertStringContainsString('...', $text, 'Streaming suffix missing');
    }

    #[Test]
    public function testApprovalBlockShowsGlyph(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'ap',
                kind: TranscriptBlockKindEnum::Approval,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'Approve?',
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('🔐', $text, 'Approval glyph missing');
        $this->assertStringContainsString('Approve?', $text, 'Approval text missing');
    }

    #[Test]
    public function testQuestionBlockShowsGlyph(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'q',
                kind: TranscriptBlockKindEnum::Question,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'What?',
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('?', $text, 'Question glyph missing');
        $this->assertStringContainsString('What?', $text, 'Question text missing');
    }

    #[Test]
    public function testCancelledBlockShowsGlyph(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'cn',
                kind: TranscriptBlockKindEnum::Cancelled,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'aborted',
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('✕', $text, 'Cancelled glyph missing');
        $this->assertStringContainsString('aborted', $text, 'Cancelled text missing');
    }

    /* ───── RENDER-03: Markdown and thinking behavior ───── */

    #[Test]
    public function testHiddenThinkingShowsPlaceholderNotContent(): void
    {
        // When thinking visible=false, raw content must NOT appear.
        // Only the placeholder "  ⋯ Thinking" should render.
        $config = new TuiTranscriptConfig(thinking: new TuiTranscriptThinkingConfig(visible: false));
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            displayConfig: $config,
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'th',
                kind: TranscriptBlockKindEnum::AssistantThinking,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'this contains **private** reasoning data',
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        // The placeholder glyph and text must appear
        $this->assertStringContainsString('⋯', $text, 'Thinking glyph missing for hidden block');
        $this->assertStringContainsString('Thinking', $text, 'Thinking placeholder text missing');

        // Raw content must NOT appear
        $this->assertStringNotContainsString('private reasoning', $text);
    }

    #[Test]
    public function testCollapsedFlagDoesNotHideThinkingWhenConfigVisible(): void
    {
        // Thinking visibility is driven by TuiTranscriptConfig, NOT
        // by TranscriptBlock::collapsed. With default config (visible=true),
        // a collapsed block must still show its content.
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'th',
                kind: TranscriptBlockKindEnum::AssistantThinking,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'collapsed but visible',
                collapsed: true,
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('collapsed but visible', $text,
            'Collapsed thinking must show content when config says visible',
        );
    }

    #[Test]
    public function testCollapsedFlagDoesNotRevealThinkingWhenConfigHidden(): void
    {
        // Even with collapsed=true, if config says hidden, content is hidden.
        $config = new TuiTranscriptConfig(thinking: new TuiTranscriptThinkingConfig(visible: false));
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            displayConfig: $config,
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'th',
                kind: TranscriptBlockKindEnum::AssistantThinking,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'secret',
                collapsed: true,
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringNotContainsString('secret', $text,
            'Collapsed thinking must NOT show content when config says hidden',
        );
        // Placeholder must still appear
        $this->assertStringContainsString('⋯', $text);
        $this->assertStringContainsString('Thinking', $text);
    }

    #[Test]
    public function testAssistantMessageRendersBoldMarkdown(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'a1',
                kind: TranscriptBlockKindEnum::AssistantMessage,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'Use **bold** for emphasis',
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        // Markdown bold should be rendered (not shown as literal **bold**)
        $this->assertStringContainsString('bold', $text);
        $this->assertStringNotContainsString('**bold**', $text,
            'Markdown bold delimiters must not appear literally',
        );
        $this->assertStringContainsString('◇', $text, 'Assistant glyph missing');
    }

    #[Test]
    public function testUserMessageRendersMarkdownAndInlineHtmlAsCode(): void
    {
        // Ordinary UserMessage stays Markdown-rendered. Patched Symfony TUI maps
        // parsed HtmlInline to existing inline-code style, so raw Session 4 input
        // remains fully visible with the ❯ glyph while backtick code still works.
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'u1',
                kind: TranscriptBlockKindEnum::UserMessage,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'Check where we are using <system-reminder>? Run `bin/console`',
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('Check where we are using <system-reminder>?', $text,
            'Raw inline HTML must remain fully visible via HtmlInline-as-code rendering',
        );
        $this->assertStringContainsString('bin/console', $text);
        $this->assertStringNotContainsString('`bin/console`', $text,
            'Inline code backticks must not appear literally',
        );
        $this->assertStringContainsString('❯', $text, 'User glyph missing');
    }

    #[Test]
    public function testVisibleThinkingRendersMarkdownContent(): void
    {
        // Default config (thinkingVisible=true) renders content through MarkdownWidget
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'th',
                kind: TranscriptBlockKindEnum::AssistantThinking,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'reasoning with *italic* and `code`',
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        // Markdown rendered, raw delimiters consumed
        $this->assertStringContainsString('reasoning with', $text);
        $this->assertStringContainsString('italic', $text);
        $this->assertStringContainsString('code', $text);
        $this->assertStringNotContainsString('*italic*', $text,
            'Italic delimiters must not appear literally',
        );
        $this->assertStringNotContainsString('`code`', $text,
            'Code backticks must not appear literally',
        );
        $this->assertStringContainsString('⋯', $text, 'Thinking glyph missing');
    }

    #[Test]
    public function testVirtualToolCallShowsYamlArgsWithoutFences(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'read',
                meta: [
                    'tool_name' => 'read',
                    'arguments' => ['path' => './virtual.txt', 'max_bytes' => 512],
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('read', $text);
        $this->assertStringNotContainsString('```', $text);
        $this->assertStringContainsString('path:', $text);
        $this->assertStringContainsString('./virtual.txt', $text);
    }

    #[Test]
    public function testVirtualToolCallArgumentKeysUseConfiguredThemeColorDistinctFromToolTitle(): void
    {
        $palette = new ThemePalette('virtual-tool-args', [
            ThemeColorEnum::ToolTitle->value => '#00ffff',
            ThemeColorEnum::ToolArgumentKey->value => '#ff00ff',
            ThemeColorEnum::ToolArgumentValue->value => '',
            ThemeColorEnum::Muted->value => '#718096',
            ThemeColorEnum::Text->value => '',
        ]);
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID, palette: $palette);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc-args',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'read',
                meta: [
                    'tool_name' => 'read',
                    'arguments' => ['path' => './colored.txt'],
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $ansi = $harness->ansiOutput();
        $plain = $harness->plainScreenText();

        $this->assertStringContainsString('read', $plain);
        $this->assertStringContainsString('path:', $plain);
        $this->assertStringContainsString("\033[38;2;0;255;255m", $ansi, 'Tool title should use configured cyan');
        $this->assertStringContainsString("\033[38;2;255;0;255m", $ansi, 'Argument key should use configured magenta');
        $this->assertMatchesRegularExpression(
            '/\x1b\[38;2;255;0;255mpath\x1b\[39m:/',
            $ansi,
            'Argument key path must carry ToolArgumentKey ANSI, not ToolTitle',
        );
    }

    #[Test]
    public function testVirtualViewImageExchangeArgumentKeyUsesConfiguredThemeColor(): void
    {
        $palette = new ThemePalette('virtual-view-image-args', [
            ThemeColorEnum::ToolTitle->value => '#00ffff',
            ThemeColorEnum::ToolArgumentKey->value => '#ff00ff',
            ThemeColorEnum::ToolArgumentValue->value => '',
            ThemeColorEnum::ToolOutput->value => '#39ff14',
            ThemeColorEnum::Muted->value => '#718096',
            ThemeColorEnum::Text->value => '',
        ]);
        $harness = new VirtualTuiHarness(rows: 35, sessionId: self::SESSION_ID, palette: $palette, displayState: new TranscriptDisplayState(previewableBlocksExpanded: true, compactGroups: false));
        $image = ['path' => '/tmp/shot.png', 'media_type' => 'image/png', 'width' => 10, 'height' => 20, 'bytes' => 99];
        $raw = ['type' => 'view_image', ...$image, 'processed_dimensions' => true, 'exceeds_encoded_limit' => true, 'warning' => 'provider limit exceeded',
            'attachment_refs' => [['type' => 'image_ref', ...$image]],
        ];
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $arguments = ['path' => '/tmp/shot.png'];
        $projector->accept(new RuntimeEvent('tool_execution.started', self::SESSION_ID, 1, ['tool_call_id' => 'call', 'tool_name' => 'view_image', 'arguments' => $arguments]));
        $message = new ExecuteToolCall(self::SESSION_ID, 1, 'step', 1, 'key', 'call', 'view_image', $arguments, 0);
        $text = 'Image attached: /tmp/shot.png (image/png, 10x20, 99 bytes). Resized for provider. Image exceeds the provider encoded size limit. Warning: provider limit exceeded';
        $result = new ToolResult('call', 'view_image', [['type' => 'text', 'text' => $text]], ['raw_result' => $raw], structuredContent: $raw);
        $event = $mapper->toRuntimeEvent(new RunEvent(self::SESSION_ID, 2, 1, RunEventTypeEnum::ToolExecutionEnd->value,
            $codec->toEventPayload(ToolCallResultFactory::fromExecuteToolCallAndToolResult($message, $result))));
        $this->assertNotNull($event);
        $projector->accept($event);
        $harness->screen()->setTranscriptBlocks($projector->blocks());
        $harness->screen()->setWorkingVisible(false);

        $ansi = $harness->ansiOutput();
        $plain = $harness->plainScreenText();

        $this->assertStringContainsString('view_image', $plain);
        $this->assertStringContainsString('path:', $plain);
        $this->assertStringContainsString('/tmp/shot.png', $plain);
        $this->assertStringContainsString('media: image/png', $plain);
        $this->assertStringContainsString('size: 10x20', $plain);
        $this->assertStringContainsString('bytes: 99', $plain);
        $this->assertStringContainsString('processed: resized for provider', $plain);
        $this->assertStringContainsString('warning: provider limit exceeded', $plain);
        $this->assertStringNotContainsString('type: view_image', $plain);
        $this->assertMatchesRegularExpression(
            '/\x1b\[38;2;255;0;255mpath\x1b\[39m:/',
            $ansi,
            'view_image exchange argument key must use ToolArgumentKey ANSI',
        );
        $this->assertStringContainsString("\033[38;2;0;255;255m", $ansi, 'view_image tool title should remain distinct');
    }

    #[Test]
    public function testVirtualToolResultLiteralEllipsisKeepsToolOutputColor(): void
    {
        $palette = new ThemePalette('virtual-literal-ellipsis', [
            ThemeColorEnum::ToolOutput->value => '#39ff14',
            ThemeColorEnum::Muted->value => '#718096',
            ThemeColorEnum::Text->value => '',
        ]);
        $body = implode("\n", [
            '… literal ellipsis in tool output',
            'line1',
            'line2',
            'line3',
        ]);
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            palette: $palette,
            displayConfig: new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 2)),
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tr-literal-ellipsis',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 1,
                text: $body,
                meta: ['tool_name' => 'write', 'result' => $body, 'is_error' => false],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $ansi = $harness->ansiOutput();
        $plain = $harness->plainScreenText();

        $this->assertStringContainsString('… literal ellipsis in tool output', $plain);
        $this->assertStringContainsString('… 2 more lines', $plain);
        $this->assertMatchesRegularExpression(
            '/\x1b\[38;2;57;255;20m\s*… literal ellipsis in tool output/',
            $ansi,
            'Literal U+2026 tool output must keep ToolOutput color',
        );
        $this->assertMatchesRegularExpression(
            '/\x1b\[3m(?:\x1b\[[0-9;]*m)*… 2 more lines/',
            $ansi,
            'Generated collapsed indicator must stay muted+italic',
        );
        $this->assertDoesNotMatchRegularExpression(
            '/\x1b\[38;2;57;255;20m\s*… 2 more lines/',
            $ansi,
            'Generated collapsed indicator must not inherit ToolOutput color',
        );
    }

    #[Test]
    public function testVirtualLongToolResultPreviewsByDefault(): void
    {
        $body = implode("\n", ['v0', 'v1', 'v2', 'v3', 'v4']);
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            displayConfig: new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 2)),
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tr',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 2,
                text: $body,
                meta: ['tool_name' => 'write', 'result' => $body, 'is_error' => false],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('v0', $text);
        $this->assertStringContainsString('v1', $text);
        $this->assertStringNotContainsString('v2', $text);
        $this->assertStringNotContainsString('v4', $text);
        $this->assertStringContainsString('… 3 more lines', $text);
    }

    #[Test]
    public function testVirtualLongToolResultRendersFullWhenPreviewExpanded(): void
    {
        $body = implode("\n", ['full0', 'full1', 'full2']);
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            displayConfig: new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 1)),
            displayState: new TranscriptDisplayState(previewableBlocksExpanded: true, compactGroups: false),
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tr-full',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 2,
                text: $body,
                meta: ['tool_name' => 'read', 'result' => $body, 'is_error' => false],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('full2', $text);
        $this->assertStringNotContainsString('more line', $text);
    }

    #[Test]
    public function testVirtualLongToolCallArgumentsPreviewByDefault(): void
    {
        $patchLines = [];
        for ($i = 0; $i < 8; ++$i) {
            $patchLines[] = '+line'.$i;
        }
        $patch = implode('
', array_merge(['---', '+++', '@@'], $patchLines));
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            displayConfig: new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(diffLines: 3)),
            displayState: new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false),
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc-long',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'edit',
                meta: [
                    'tool_name' => 'edit',
                    'arguments' => ['path' => '/tmp/test.md', 'patch' => $patch],
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('path: /tmp/test.md', $text);
        $this->assertStringNotContainsString('patch: |', $text);
        $this->assertStringNotContainsString('+line7', $text);
        $this->assertStringContainsString('more line', $text);
    }

    #[Test]
    public function testVirtualLongToolCallArgumentsRenderFullWhenPreviewExpanded(): void
    {
        $patchLines = [];
        for ($i = 0; $i < 5; ++$i) {
            $patchLines[] = '+line'.$i;
        }
        $patch = implode('
', array_merge(['---', '+++', '@@'], $patchLines));
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            displayConfig: new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(diffLines: 2)),
            displayState: new TranscriptDisplayState(previewableBlocksExpanded: true, compactGroups: false),
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc-expanded',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'edit',
                meta: [
                    'tool_name' => 'edit',
                    'arguments' => ['path' => '/tmp/test.md', 'patch' => $patch],
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('+line4', $text);
        $this->assertStringNotContainsString('more line', $text);
    }

    #[Test]
    public function testVirtualEditToolCallRendersDiffInCardBody(): void
    {
        $patch = "--- a/x\n+++ b/x\n@@\n-old\n+new";
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc-edit-virtual',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'edit',
                meta: [
                    'tool_name' => 'edit',
                    'arguments' => ['path' => 'src/Foo.php', 'patch' => $patch],
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('edit', $text);
        $this->assertStringContainsString('path: src/Foo.php', $text);
        $this->assertStringContainsString('+new', $text);
        $this->assertStringNotContainsString('patch: |', $text);
    }

    #[Test]
    public function testVirtualWriteToolCallRendersContentPreview(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc-write-virtual',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'write',
                meta: [
                    'tool_name' => 'write',
                    'arguments' => ['path' => 'out.txt', 'content' => "alpha\nbeta"],
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();

        $this->assertStringContainsString('write', $text);
        $this->assertStringContainsString('path: out.txt', $text);
        $this->assertStringContainsString('alpha', $text);
        $this->assertStringNotContainsString('content: |', $text);
    }

    #[Test]
    public function testVirtualAskHumanSequenceShowsQuestionWithoutPayloadNoise(): void
    {
        $prompt = "List:\n1. **first**\n2. second";
        $json = '{"kind":"interrupt","question_id":"ah_virtual","prompt":"List"}';
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc-ask',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'ask_human',
                meta: [
                    'tool_name' => 'ask_human',
                    'arguments' => ['prompt' => $prompt, 'schema' => ['type' => 'string']],
                ],
            ),
            new TranscriptBlock(
                id: 'tr-ask',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 2,
                text: $json,
                meta: ['tool_name' => 'ask_human', 'result' => $json, 'is_error' => false],
            ),
            new TranscriptBlock(
                id: 'q-ask',
                kind: TranscriptBlockKindEnum::Question,
                runId: self::SESSION_ID,
                seq: 3,
                text: $prompt,
                meta: ['prompt' => $prompt, 'status' => 'pending'],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $harness->plainScreenText());

        $this->assertStringContainsString(TranscriptGlyphs::GLYPH_QUESTION, $plain);
        $this->assertStringContainsString('first', $plain);
        $this->assertStringNotContainsString('**first**', $plain);
        $this->assertStringNotContainsString('kind":"interrupt', $plain);
        $this->assertStringNotContainsString('question_id', $plain);
        $this->assertStringNotContainsString('schema', $plain);
        $this->assertStringNotContainsString('ask_human', $plain);
    }

    #[Test]
    public function testDuplicateToolResultsForSameCallIdCollapseInChatScreen(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc-1',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'bash',
                meta: [
                    'tool_call_id' => 'call-a',
                    'tool_name' => 'bash',
                    'arguments' => ['command' => 'composer install'],
                ],
            ),
            new TranscriptBlock(
                id: 'tr-empty',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 2,
                text: 'bash',
                meta: [
                    'tool_call_id' => 'call-a',
                    'tool_name' => 'bash',
                    'result' => '',
                    'is_error' => false,
                ],
            ),
            new TranscriptBlock(
                id: 'tr-full',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 3,
                text: 'bash',
                meta: [
                    'tool_call_id' => 'call-a',
                    'tool_name' => 'bash',
                    'result' => "Installing dependencies...\n",
                    'is_error' => false,
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();
        $this->assertSame(1, substr_count($text, 'bash'), 'Expected one collapsed bash card: '.$text);
        $this->assertStringContainsString('composer install', $text);
        $this->assertStringContainsString('Installing dependencies', $text);
    }

    #[Test]
    public function testTurnSummaryUsesFirstStartAcrossStepsAndSurvivesReplay(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new RunLifecycleProjectionSubscriber());
        $dispatcher->addSubscriber(new CancellationProjectionSubscriber());
        $mapper = new RuntimeEventMapper($dispatcher, new ToolExecutionEndPayloadCodec($serializer), $serializer);
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $start = new \DateTimeImmutable('2025-01-01 23:50:30', \IntlTimeZone::createDefault()->toDateTimeZone());
        foreach ([
            [RunEventTypeEnum::RunStarted, 0, []],
            [RunEventTypeEnum::TurnAdvanced, 600, []],
            [RunEventTypeEnum::AgentEnd, 690, ['reason' => 'completed']],
            [RunEventTypeEnum::TurnAdvanced, 3600, []],
            [RunEventTypeEnum::AgentEnd, 3602, ['reason' => 'failed', 'error' => 'original error']],
            [RunEventTypeEnum::TurnAdvanced, 7200, []],
            [RunEventTypeEnum::AgentEnd, 7213, ['reason' => 'cancelled']],
        ] as $index => [$type, $offset, $payload]) {
            $event = $mapper->toRuntimeEvent(new RunEvent(self::SESSION_ID, $index + 1, 1, $type->value, $payload, $start->modify('+'.$offset.' seconds')));
            $this->assertNotNull($event);
            $projector->accept($event);
        }
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks($projector->blocks());
        $text = $harness->plainScreenText();
        $this->assertStringContainsString('Worked for 11m30s · done 2025-01-02 00:02', $text);
        $this->assertSame(1, substr_count($text, 'Worked for'));
        $this->assertStringContainsString('Failed after 2s', $text);
        $this->assertStringContainsString('original error', $text);
        $this->assertStringContainsString('Cancelled after 13s', $text);
    }

    public function testParallelBashToolExchangesCollapseInChatScreen(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc-1',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'bash',
                meta: [
                    'tool_call_id' => 'call-a',
                    'tool_name' => 'bash',
                    'arguments' => ['command' => 'find bin'],
                ],
            ),
            new TranscriptBlock(
                id: 'tr-1',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 2,
                text: 'bash',
                meta: [
                    'tool_call_id' => 'call-a',
                    'tool_name' => 'bash',
                    'result' => '/path/bin/console',
                    'is_error' => false,
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $text = $harness->plainScreenText();
        $this->assertSame(1, substr_count($text, 'bash'), 'Collapsed exchange should show one bash header: '.$text);
        $this->assertStringContainsString('find bin', $text);
        $this->assertStringContainsString('/path/bin/console', $text);
    }

    #[Test]
    public function testDistinctBlocksHaveBlankLineSeparationAcrossWidths(): void
    {
        foreach ([80, 120] as $columns) {
            $harness = new VirtualTuiHarness(columns: $columns, sessionId: self::SESSION_ID);
            $harness->screen()->setTranscriptBlocks([
                new TranscriptBlock(
                    id: 'u-gap',
                    kind: TranscriptBlockKindEnum::UserMessage,
                    runId: self::SESSION_ID,
                    seq: 1,
                    text: 'prompt for spacing',
                ),
                new TranscriptBlock(
                    id: 'a-gap',
                    kind: TranscriptBlockKindEnum::AssistantMessage,
                    runId: self::SESSION_ID,
                    seq: 2,
                    text: 'assistant spacing reply',
                ),
                new TranscriptBlock(
                    id: 'tc-gap',
                    kind: TranscriptBlockKindEnum::ToolCall,
                    runId: self::SESSION_ID,
                    seq: 3,
                    text: 'bash',
                    meta: [
                        'tool_call_id' => 'call-gap',
                        'tool_name' => 'bash',
                        'arguments' => ['command' => 'echo spacing'],
                    ],
                ),
            ]);
            $harness->screen()->setWorkingVisible(false);

            $text = $harness->plainScreenText();
            $this->assertMatchesRegularExpression(
                '/prompt for spacing\n\s*\n.*assistant spacing reply/s',
                $text,
                "Expected blank row between user and assistant at width {$columns}",
            );
            $this->assertMatchesRegularExpression(
                '/assistant spacing reply\n\s*\n.*●/s',
                $text,
                "Expected blank row between assistant and tool at width {$columns}",
            );
        }
    }

    #[Test]
    public function testCollapsedPreviewEllipsisIsItalicInAnsiOutput(): void
    {
        $body = implode("\n", ['line0', 'line1', 'line2', 'line3']);
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            displayConfig: new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 2)),
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tr-italic',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 1,
                text: $body,
                meta: ['tool_name' => 'write', 'result' => $body, 'is_error' => false],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $ansi = $harness->ansiOutput();
        $this->assertMatchesRegularExpression(
            '/\x1b\[3m(?:\x1b\[[0-9;]*m)*… 2 more lines/',
            $ansi,
            'Collapsed ellipsis must carry italic ANSI styling',
        );
        $this->assertStringContainsString('… 2 more lines', $harness->plainScreenText());
        $this->assertStringNotContainsString('line3', $harness->plainScreenText());
    }

    #[Test]
    public function testWideGlyphMarkersAlignTextColumnWithNarrowGlyphs(): void
    {
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID);
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tool-align',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'bash',
                meta: [
                    'tool_call_id' => 'call-align',
                    'tool_name' => 'bash',
                    'arguments' => ['command' => 'true'],
                ],
            ),
            new TranscriptBlock(
                id: 'progress-align',
                kind: TranscriptBlockKindEnum::Progress,
                runId: self::SESSION_ID,
                seq: 2,
                text: 'working on it',
            ),
            new TranscriptBlock(
                id: 'approval-align',
                kind: TranscriptBlockKindEnum::Approval,
                runId: self::SESSION_ID,
                seq: 3,
                text: 'needs approval',
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $lines = preg_split("/\n/", $harness->plainScreenText()) ?: [];
        $toolLine = null;
        $progressLine = null;
        $approvalLine = null;
        foreach ($lines as $line) {
            if (null === $toolLine && str_contains($line, '●') && str_contains($line, 'bash')) {
                $toolLine = $line;
            }
            if (null === $progressLine && str_contains($line, '⏳') && str_contains($line, 'working on it')) {
                $progressLine = $line;
            }
            if (null === $approvalLine && str_contains($line, '🔐') && str_contains($line, 'needs approval')) {
                $approvalLine = $line;
            }
        }

        $this->assertNotNull($toolLine, 'Tool marker line missing');
        $this->assertNotNull($progressLine, 'Progress marker line missing');
        $this->assertNotNull($approvalLine, 'Approval marker line missing');

        $toolTextCol = AnsiUtils::visibleWidth(mb_substr($toolLine, 0, (int) mb_strpos($toolLine, 'bash')));
        $progressTextCol = AnsiUtils::visibleWidth(mb_substr($progressLine, 0, (int) mb_strpos($progressLine, 'working on it')));
        $approvalTextCol = AnsiUtils::visibleWidth(mb_substr($approvalLine, 0, (int) mb_strpos($approvalLine, 'needs approval')));
        $this->assertSame($toolTextCol, $progressTextCol, 'Progress text should share tool text column: '.$progressLine);
        $this->assertSame($toolTextCol, $approvalTextCol, 'Approval text should share tool text column: '.$approvalLine);
    }
}
