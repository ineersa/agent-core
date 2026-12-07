<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Listener;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Message\ToolCallResult;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Config\TuiTranscriptPreviewsConfig;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ToolProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventMapper;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\Tui\Command\Hotkey\HotkeyRegistry;
use Ineersa\Tui\Listener\AppHotkeyRegistrar;
use Ineersa\Tui\Listener\PreviewExpansionInputListener;
use Ineersa\Tui\Runtime\SubagentLiveChildDTO;
use Ineersa\Tui\Runtime\SubagentLiveStatusEnum;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Transcript\HotkeyTableWidget;
use Ineersa\Tui\Transcript\ThemeStyleSheetFactory;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use Ineersa\Tui\Transcript\TranscriptGlyphs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Widget\ContainerWidget;

/**
 * Test thesis: Ctrl+O (\x0f) through the real TUI input loop toggles
 * session-local preview expansion and re-renders previewable tool bodies.
 */
#[CoversClass(PreviewExpansionInputListener::class)]
final class PreviewExpansionInputListenerTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideCtrlOSequences(): iterable
    {
        yield 'legacy' => ["\x0f"];
        yield 'kitty' => ["\x1b[111;5u"];
    }

    public function testCtrlGTogglesCompactGroupingIndependentlyOfPreviewExpansion(): void
    {
        // The test starts in the ordinary view and toggles compact grouping on.
        $display = new TranscriptDisplayState(compactGroups: false);
        $harness = new VirtualTuiHarness(displayState: $display);
        $state = new TuiSessionState('virtual-startup-session');
        $state->transcriptDisplayState = $display;
        $context = $this->buildTuiContext()->withTui($harness->tui())->withState($state)->withScreen($harness->screen())->build();
        (new PreviewExpansionInputListener())->register($context);
        $harness->startInputLoop();
        $harness->screen()->setWorkingVisible(false);
        $meta = ['tool_call_id' => 'compact', 'tool_name' => 'bash', 'arguments' => ['command' => 'echo compact']];
        $state->transcript = [
            new TranscriptBlock('call', TranscriptBlockKindEnum::ToolCall, 'virtual-startup-session', 1, 'bash', $meta),
            new TranscriptBlock('result', TranscriptBlockKindEnum::ToolResult, 'virtual-startup-session', 2, 'VISIBLE_OUTPUT', [...$meta, 'is_error' => false]),
        ];
        $harness->screen()->setTranscriptBlocks($state->transcript);
        $off = $harness->plainScreenText();
        $this->assertStringContainsString('VISIBLE_OUTPUT', $off);

        $harness->sendInput("\x07");
        $this->assertTrue($display->compactGroups);
        $this->assertFalse($display->previewableBlocksExpanded);
        $compact = $harness->plainScreenText();
        $this->assertStringContainsString('● bash  $ echo compact', $compact);
        $this->assertStringNotContainsString('VISIBLE_OUTPUT', $compact);

        $harness->sendInput("\x0f");
        $this->assertTrue($display->previewableBlocksExpanded);
        $this->assertTrue($display->compactGroups);
        $harness->sendInput("\x0f");
        $harness->sendInput("\x1b[103;5u");
        $this->assertFalse($display->compactGroups);
        $this->assertSame($off, $harness->plainScreenText());
    }

    #[Test]
    #[DataProvider('provideCtrlOSequences')]
    public function ctrlOTogglesLongToolExchangePreviewOnRealInputPath(string $sequence): void
    {
        $displayConfig = new TuiTranscriptConfig(
            previews: new TuiTranscriptPreviewsConfig(toolResultLines: 2, diffLines: 2),
        );
        $displayState = new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false);
        $harness = new VirtualTuiHarness(
            sessionId: 'preview-toggle-session',
            displayConfig: $displayConfig,
            displayState: $displayState,
        );

        $state = new TuiSessionState('preview-toggle-session');
        $state->transcriptDisplayState = $displayState;

        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->build();

        (new PreviewExpansionInputListener())->register($context);
        $harness->startInputLoop();

        $resultLines = [];
        for ($i = 0; $i < 12; ++$i) {
            $resultLines[] = 'deep_line_'.$i;
        }
        $resultBody = implode("\n", $resultLines);

        $state->transcript = [
            new TranscriptBlock(
                id: 'tc-bash',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: 'preview-toggle-session',
                seq: 1,
                text: 'bash',
                meta: [
                    'tool_call_id' => 'call-preview',
                    'tool_name' => 'bash',
                    'arguments' => ['command' => 'echo preview'],
                ],
            ),
            new TranscriptBlock(
                id: 'tr-bash',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: 'preview-toggle-session',
                seq: 2,
                text: 'bash',
                meta: [
                    'tool_call_id' => 'call-preview',
                    'tool_name' => 'bash',
                    'result' => $resultBody,
                    'is_error' => false,
                ],
            ),
        ];
        $harness->screen()->setTranscriptBlocks($state->transcript);
        $harness->screen()->setWorkingVisible(false);

        $collapsed = $harness->plainScreenText();
        $this->assertStringContainsString('deep_line_11', $collapsed);
        $this->assertStringNotContainsString('deep_line_0', $collapsed);
        $this->assertStringContainsString('earlier line', $collapsed);

        $harness->sendInput($sequence);

        $this->assertTrue($displayState->previewableBlocksExpanded);
        $expanded = $harness->plainScreenText();
        $this->assertStringContainsString('deep_line_11', $expanded);
        $this->assertStringNotContainsString('earlier line', $expanded);
        $this->assertStringContainsString('deep_line_0', $expanded);

        $harness->sendInput($sequence);

        $this->assertFalse($displayState->previewableBlocksExpanded);
        $collapsedAgain = $harness->plainScreenText();
        $this->assertStringContainsString('deep_line_11', $collapsedAgain);
        $this->assertStringNotContainsString('deep_line_0', $collapsedAgain);
        $this->assertStringContainsString('earlier line', $collapsedAgain);
    }

    #[Test]
    #[DataProvider('provideCtrlOSequences')]
    public function ctrlODoesNotChangeUserAssistantBlockText(string $sequence): void
    {
        $displayState = new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false);
        $harness = new VirtualTuiHarness(
            sessionId: 'preview-stable-session',
            displayState: $displayState,
        );
        $state = new TuiSessionState('preview-stable-session');
        $state->transcriptDisplayState = $displayState;

        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->build();

        (new PreviewExpansionInputListener())->register($context);
        $harness->startInputLoop();

        $state->transcript = [
            new TranscriptBlock(
                id: 'u-1',
                kind: TranscriptBlockKindEnum::UserMessage,
                runId: 'preview-stable-session',
                seq: 1,
                text: 'USER_STABLE_MARKER',
            ),
            new TranscriptBlock(
                id: 'a-1',
                kind: TranscriptBlockKindEnum::AssistantMessage,
                runId: 'preview-stable-session',
                seq: 2,
                text: 'ASSISTANT_STABLE_MARKER',
            ),
        ];
        $harness->screen()->setTranscriptBlocks($state->transcript);
        $harness->screen()->setWorkingVisible(false);

        $before = $harness->plainScreenText();
        $harness->sendInput($sequence);
        $after = $harness->plainScreenText();

        $this->assertStringContainsString('USER_STABLE_MARKER', $before);
        $this->assertStringContainsString('ASSISTANT_STABLE_MARKER', $before);
        $this->assertStringContainsString('USER_STABLE_MARKER', $after);
        $this->assertStringContainsString('ASSISTANT_STABLE_MARKER', $after);
        $this->assertStringContainsString(TranscriptGlyphs::GLYPH_USER_MESSAGE, $after);
        $this->assertStringContainsString(TranscriptGlyphs::GLYPH_ASSISTANT_MESSAGE, $after);
    }

    #[Test]
    public function appHotkeyRegistrarListsCtrlOForHotkeyCatalog(): void
    {
        $harness = new VirtualTuiHarness();
        $state = new TuiSessionState('hotkey-session');
        $hotkeyRegistry = new HotkeyRegistry();

        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->build();

        (new AppHotkeyRegistrar($hotkeyRegistry))->register($context);

        $groups = $hotkeyRegistry->grouped();
        $found = false;
        foreach ($groups['Global'] ?? [] as $binding) {
            if (\in_array('ctrl+o', $binding->keys, true)) {
                $found = true;
                $this->assertStringContainsString('preview', strtolower($binding->action));
                break;
            }
        }
        $this->assertTrue($found, 'Hotkey catalog must include ctrl+o binding');

        $widget = new HotkeyTableWidget($groups);
        $root = new ContainerWidget();
        $root->add($widget);
        $lines = (new Renderer(
            (new ThemeStyleSheetFactory())->createHotkeyTable($harness->screen()->theme()->getPalette()),
        ))->renderFrame($root, 100, 40)->toArray();
        $styled = implode("\n", $lines);
        $this->assertStringContainsString('Ctrl+O', $styled);
        $this->assertStringContainsString('Ctrl+G', $styled);
        $this->assertStringContainsString('Keyboard shortcuts', $styled);
    }

    #[Test]
    public function ctrlOExpandsSubagentHandoffMarkdownOnRealInputPath(): void
    {
        $displayConfig = new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 2));
        $displayState = new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false);
        $harness = new VirtualTuiHarness(
            sessionId: 'subagent-handoff-preview',
            displayConfig: $displayConfig,
            displayState: $displayState,
        );

        $state = new TuiSessionState('subagent-handoff-preview');
        $state->transcriptDisplayState = $displayState;

        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->build();

        (new PreviewExpansionInputListener())->register($context);
        $harness->startInputLoop();

        $handoff = 'line0
line1
line2
line3
line4
line5
line6
line7
line8
line9';
        $state->transcript = [
            new TranscriptBlock(
                id: 'tr-subagent',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: 'subagent-handoff-preview',
                seq: 1,
                text: '',
                meta: [
                    'tool_name' => 'subagent',
                    'subagent_progress' => SubagentProgressSerializerTestSupport::denormalizer()->denormalize([
                        'status' => 'completed',
                        'agent_name' => 'scout',
                        'artifact_id' => 'agent_done',
                        'agent_run_id' => 'child-run-1',
                        'task_summary' => 'task',
                        'model' => 'deepseek/deepseek-v4-flash',
                        'reasoning' => 'medium',
                    ], SubagentProgressSnapshotDTO::class),
                    'details' => ['handoff_markdown' => $handoff],
                ],
            ),
        ];
        $harness->screen()->setTranscriptBlocks($state->transcript);
        $harness->screen()->setWorkingVisible(false);

        $collapsed = $harness->plainScreenText();
        $this->assertStringContainsString('line0', $collapsed);
        $this->assertStringNotContainsString('line9', $collapsed);
        $this->assertStringContainsString('Ctrl+O to expand handoff', $collapsed);

        $harness->sendInput("\x0f");

        $expanded = $harness->plainScreenText();
        $this->assertStringContainsString('line9', $expanded);
        $this->assertStringNotContainsString('Ctrl+O to expand handoff', $expanded);
    }

    #[Test]
    #[TestWith(['subagent', false])]
    #[TestWith(['agent_resume', false])]
    #[TestWith(['agent_resume', true])]
    #[TestWith(['subagent', true])]
    public function ctrlOExpandsNativeChildHandoffOnRealInputPath(string $tool, bool $omitted): void
    {
        $displayConfig = new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 2));
        $displayState = new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false);
        $harness = new VirtualTuiHarness(
            sessionId: 'subagent-handoff-preview',
            displayConfig: $displayConfig,
            displayState: $displayState,
        );

        $state = new TuiSessionState('subagent-handoff-preview');
        $state->transcriptDisplayState = $displayState;

        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->build();

        (new PreviewExpansionInputListener())->register($context);
        $harness->startInputLoop();

        $handoff = 'line0
line1
line2
line3
line4
line5
line6
line7
line8
line9';
        $runId = 'subagent-handoff-preview';
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $codec = new ToolExecutionEndPayloadCodec($serializer);
        $mapper = new RuntimeEventMapper(new EventDispatcher(), $codec, $serializer);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), $serializer));
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $projector->accept(new RuntimeEvent('tool_execution.started', $runId, 1, ['tool_call_id' => 'call', 'tool_name' => $tool]));
        $projector->accept(new RuntimeEvent('tool_execution.output_delta', $runId, 2, [
            'tool_call_id' => 'call', 'tool_name' => $tool,
            'subagent_progress' => [
                'status' => 'completed', 'agent_name' => 'scout', 'artifact_id' => 'agent_done',
                'agent_run_id' => 'child-run-1', 'task_summary' => 'task', 'model' => 'test/model', 'reasoning' => 'medium',
            ],
        ]));
        $result = new ToolCallResult($runId, 1, 'step', 1, 'key', 'call', 0, [
            'tool_name' => $tool,
            'content' => [['type' => 'text', 'text' => $omitted ? 'Retrieve this exact handoff: agent_retrieve artifact_id=agent_done mode=handoff_history handoff_id=frozen-id' : 'Subagent scout completed.']],
            'details' => $omitted ? null : ['handoff_markdown' => $handoff],
        ]);
        $projector->accept($mapper->toRuntimeEvent(new RunEvent($runId, 3, 1, RunEventTypeEnum::ToolExecutionEnd->value, $codec->toEventPayload($result))));
        $state->replaceTranscript($projector->blocks());
        $harness->screen()->setTranscriptBlocks($state->transcript);
        $harness->screen()->setWorkingVisible(false);

        try {
            $collapsed = $harness->plainScreenText();
            $this->assertStringContainsString('scout [completed]', $collapsed);
            if ($omitted) {
                $this->assertStringContainsString('agent_retrieve', $collapsed);
                $harness->sendInput("\x0f");
                $this->assertStringContainsString('agent_retrieve', $harness->plainScreenText());
                $this->assertStringNotContainsString('line0', $harness->plainScreenText());

                return;
            }
            $this->assertStringContainsString('line0', $collapsed);
            $this->assertStringNotContainsString('line9', $collapsed);
            $this->assertStringContainsString('Ctrl+O to expand handoff', $collapsed);
            $harness->sendInput("\x0f");
            $this->assertStringContainsString('line9', $harness->plainScreenText());
            $harness->sendInput("\x0f");
            $this->assertStringNotContainsString('line9', $harness->plainScreenText());
        } finally {
            $harness->stopInputLoop();
        }
    }

    #[Test]
    public function ctrlOTogglesLiveViewChildTranscriptWithoutSwappingToMain(): void
    {
        $displayConfig = new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 2));
        $displayState = new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false);
        $harness = new VirtualTuiHarness(
            sessionId: 'live-preview-toggle-session',
            displayConfig: $displayConfig,
            displayState: $displayState,
        );

        $state = new TuiSessionState('live-preview-toggle-session');
        $state->transcriptDisplayState = $displayState;

        $context = $this->buildTuiContext()
            ->withTui($harness->tui())
            ->withState($state)
            ->withScreen($harness->screen())
            ->build();

        (new PreviewExpansionInputListener())->register($context);
        $harness->startInputLoop();

        // Parent transcript stays in session state but must not be rendered while live view owns the screen.
        $state->transcript = [
            new TranscriptBlock(
                id: 'main-1',
                kind: TranscriptBlockKindEnum::UserMessage,
                runId: 'live-preview-toggle-session',
                seq: 1,
                text: 'MAIN_TRANSCRIPT_SHOULD_NOT_RENDER',
            ),
        ];

        $child = new SubagentLiveChildDTO(
            agentRunId: 'child-run-1',
            artifactId: 'agent_live',
            agentName: 'scout',
            status: SubagentLiveStatusEnum::Running,
            taskSummary: 'inspect',
            lastActivityAtMs: 1,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'medium',
        );
        $state->subagentLiveView->enter($child);

        $resultLines = [];
        for ($i = 0; $i < 12; ++$i) {
            $resultLines[] = 'child_line_'.$i;
        }
        $state->subagentLiveView->replaceChildTranscript([
            new TranscriptBlock(
                id: 'tc-child',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: 'child-run-1',
                seq: 1,
                text: 'bash',
                meta: [
                    'tool_call_id' => 'call-child',
                    'tool_name' => 'bash',
                    'arguments' => ['command' => 'echo child'],
                ],
            ),
            new TranscriptBlock(
                id: 'tr-child',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: 'child-run-1',
                seq: 2,
                text: 'bash',
                meta: [
                    'tool_call_id' => 'call-child',
                    'tool_name' => 'bash',
                    'result' => implode("\n", $resultLines),
                    'is_error' => false,
                ],
            ),
        ]);
        $childTranscript = $state->subagentLiveView->childTranscript();

        $harness->screen()->setTranscriptBlocks($childTranscript);
        $harness->screen()->setWorkingVisible(false);

        $collapsed = $harness->plainScreenText();
        $this->assertStringContainsString('child_line_11', $collapsed);
        $this->assertStringNotContainsString('child_line_0', $collapsed);
        $this->assertStringNotContainsString('MAIN_TRANSCRIPT_SHOULD_NOT_RENDER', $collapsed);

        $harness->sendInput("\x0f");

        $this->assertTrue($displayState->previewableBlocksExpanded);
        $expanded = $harness->plainScreenText();
        $this->assertStringContainsString('child_line_0', $expanded);
        $this->assertStringNotContainsString('MAIN_TRANSCRIPT_SHOULD_NOT_RENDER', $expanded);

        $harness->sendInput("\x0f");

        $this->assertFalse($displayState->previewableBlocksExpanded);
        $collapsedAgain = $harness->plainScreenText();
        $this->assertStringContainsString('child_line_11', $collapsedAgain);
        $this->assertStringNotContainsString('child_line_0', $collapsedAgain);
        $this->assertStringNotContainsString('MAIN_TRANSCRIPT_SHOULD_NOT_RENDER', $collapsedAgain);

        // Live-view ownership and its projected child transcript stay untouched by the toggle.
        $this->assertTrue($state->subagentLiveView->active);
        $this->assertSame($child, $state->subagentLiveView->selected);
        $this->assertSame($childTranscript, $state->subagentLiveView->childTranscript());
    }
}
