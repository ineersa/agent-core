<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Transcript;

use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Config\TuiTranscriptPreviewsConfig;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptProjectionState;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\RunLifecycleProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\ToolProjectionSubscriber;
use Ineersa\CodingAgent\Runtime\ProjectionPipeline\TranscriptProjector;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\Tui\Tests\Support\ChildContextStatisticsFixture;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\DefaultTheme;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\MarkdownRenderSupport;
use Ineersa\Tui\Transcript\SubagentResultRenderer;
use Ineersa\Tui\Transcript\TranscriptBlockWidgetFactory;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Widget\ContainerWidget;

final class SubagentResultRendererTest extends TestCase
{
    public function testInterruptedProgressRendersOnceAndLateSuccessReplacesCancellation(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $dispatcher->addSubscriber(new RunLifecycleProjectionSubscriber());
        $projector = new TranscriptProjector($dispatcher, new TranscriptProjectionState());
        $projector->accept(new RuntimeEvent('tool_execution.started', 'parent', 1, ['tool_call_id' => 'child', 'tool_name' => 'subagent']));
        $projector->accept(new RuntimeEvent('tool_execution.output_delta', 'parent', 2, ['tool_call_id' => 'child', 'subagent_progress' => [
            'status' => 'running', 'agent_name' => 'scout', 'artifact_id' => 'artifact',
            'agent_run_id' => 'child-run', 'task_summary' => 'Inspect lifecycle',
            'model' => 'test/model', 'reasoning' => 'low', 'active_tool' => 'ACTIVE_TOOL', 'tool_count' => 2,
        ]]));
        $projector->accept(new RuntimeEvent('run.failed', 'parent', 3));
        $block = array_column($projector->blocks(), null, 'id')['tool_result_child'];
        $plain = implode("\n", $this->renderBlockLines($block));
        $this->assertStringContainsString('scout [cancelled]', $plain);
        $this->assertStringContainsString('Cancelled', $plain);
        $this->assertSame(1, substr_count($plain, 'Inspect lifecycle'));
        $this->assertStringNotContainsString('[running]', $plain);
        $this->assertStringNotContainsString('ACTIVE_TOOL', $plain);
        $this->assertStringNotContainsString('/agents-live', $plain);
        $projector->accept(new RuntimeEvent('tool_execution.completed', 'parent', 4, ['tool_call_id' => 'child', 'result' => 'Real handoff']));
        $block = array_column($projector->blocks(), null, 'id')['tool_result_child'];
        $plain = implode("\n", $this->renderBlockLines($block));
        $this->assertStringContainsString('scout [completed]', $plain);
        $this->assertStringContainsString('Real handoff', $plain);
        $this->assertStringNotContainsString('Cancelled', $plain);
        $this->assertStringNotContainsString('[cancelled]', $plain);
        $this->assertSame(1, substr_count($plain, 'Inspect lifecycle'));
    }

    public function testBackgroundSubagentAndHistoricalForkStayCompactWithStructuredProgressAndKeepDetails(): void
    {
        // A stored fork result has no fork-specific renderer; its recorded progress drives the generic card.
        $blocks = [];
        foreach (['subagent', 'fork'] as $index => $tool) {
            $blocks[] = new TranscriptBlock(
                id: 'background-'.$tool, kind: TranscriptBlockKindEnum::ToolResult, runId: 'parent', seq: $index + 1,
                text: 'DETAILS_'.$tool,
                meta: ['tool_name' => $tool, 'backgrounded' => true, 'subagent_progress' => $this->snapshot([
                    'status' => 'running', 'agent_name' => $tool, 'artifact_id' => 'artifact-'.$tool,
                    'agent_run_id' => 'child-'.$tool, 'task_summary' => 'task', 'model' => 'test/model', 'reasoning' => 'low',
                ])],
            );
        }
        $state = new TranscriptDisplayState();
        $harness = new VirtualTuiHarness(displayState: $state);
        $harness->screen()->setTranscriptBlocks($blocks);
        $text = $harness->plainScreenText();
        $this->assertStringContainsString('subagent · backgrounded', $text);
        $this->assertStringContainsString('fork · backgrounded', $text);
        $this->assertStringContainsString('Ctrl+O', $text);
        $this->assertStringNotContainsString('╭─', $text);
        $this->assertStringNotContainsString('DETAILS_', $text);
        $expanded = new VirtualTuiHarness(displayState: new TranscriptDisplayState(previewableBlocksExpanded: true));
        $expanded->screen()->setTranscriptBlocks($blocks);
        $this->assertStringContainsString('DETAILS_subagent', $expanded->plainScreenText());
        $this->assertStringContainsString('DETAILS_fork', $expanded->plainScreenText());
    }

    public function testNativeResumeHandoffAndOmissionAreReadable(): void
    {
        $progress = $this->snapshot(['status' => 'completed', 'agent_name' => 'scout', 'artifact_id' => 'a1', 'agent_run_id' => 'child', 'task_summary' => 'inspect', 'model' => 'model', 'reasoning' => 'low']);
        $handoff = implode("\n", array_map(static fn (int $i): string => 'Unique handoff line '.$i, range(1, 20)));
        $block = new TranscriptBlock(id: 'resume', kind: TranscriptBlockKindEnum::ToolResult, runId: 'parent', seq: 1, text: '', meta: [
            'tool_name' => 'agent_resume', 'subagent_progress' => $progress,
            'details' => ['handoff_markdown' => $handoff],
        ]);
        $collapsed = new VirtualTuiHarness(rows: 45);
        $collapsed->screen()->setTranscriptBlocks([$block]);
        $this->assertStringContainsString('Ctrl+O to expand handoff', $collapsed->plainScreenText());
        $this->assertStringNotContainsString('Unique handoff line 20', $collapsed->plainScreenText());
        $expanded = new VirtualTuiHarness(rows: 45, displayState: new TranscriptDisplayState(previewableBlocksExpanded: true));
        $expanded->screen()->setTranscriptBlocks([$block]);
        $this->assertStringContainsString('Unique handoff line 20', $expanded->plainScreenText());
        $meta = $block->meta;
        unset($meta['details']);
        $meta['result'] = 'Use agent_retrieve with this artifact_id.';
        $collapsed->screen()->setTranscriptBlocks([$block->with(meta: $meta)]);
        $this->assertStringContainsString('Use agent_retrieve with this artifact_id.', $collapsed->plainScreenText());
        $meta['result'] = "before\x07after";
        $collapsed->screen()->setTranscriptBlocks([$block->with(meta: $meta)]);
        $this->assertStringContainsString('beforeafter', $collapsed->plainScreenText());
        $this->assertStringNotContainsString('Ctrl+O to expand handoff', $collapsed->plainScreenText());
    }

    public function testOmittedHandoffShowsExactHistorySelectorWithoutProgress(): void
    {
        $id = '12345678-abcd-1234-abcd-123456789abc';
        $harness = new VirtualTuiHarness(rows: 30, columns: 150);
        $harness->screen()->setTranscriptBlocks([new TranscriptBlock(
            id: 'resume', kind: TranscriptBlockKindEnum::ToolResult, runId: 'parent', seq: 1, text: '', meta: [
                'tool_name' => 'agent_resume',
                'result' => "Subagent scout failed: original worker error.\nArtifact: agent_frozen\n\n".'Retrieve this exact handoff: agent_retrieve artifact_id=agent_frozen mode=handoff_history handoff_id='.$id,
            ],
        )]);
        $this->assertStringContainsString('agent_retrieve artifact_id=agent_frozen mode=handoff_history handoff_id='.$id, $harness->plainScreenText());
    }

    public function testFactoryBuildsStructuredSubagentBlock(): void
    {
        $progress = [
            'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_01HX', 'task_summary' => 'inspect runtime events', 'agent_run_id' => 'child-run-1', 'model' => 'test/model', 'reasoning' => 'medium',
            'turn_no' => 3, 'llm_step_count' => 3, 'elapsed_ms' => 18000,
        ];
        $block = new TranscriptBlock(
            id: 'tool_result_tc1',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: 'run1',
            seq: 1,
            text: 'ignored when progress present',
            meta: ['tool_name' => 'subagent', 'subagent_progress' => $this->snapshot($progress)],
            streaming: true,
        );

        $joined = implode("\n", $this->renderBlockLines($block));
        $this->assertStringContainsString('╭─', $joined);
        $this->assertStringContainsString('╰─', $joined);
        $this->assertStringContainsString('scout', $joined);
        $this->assertStringContainsString('[running]', $joined);
        $this->assertStringNotContainsString('backgrounded', $joined);
        $this->assertStringContainsString('Task inspect runtime events', $joined);
        $this->assertStringContainsString('agent_01HX', $joined);
        $this->assertStringContainsString('3 LLM steps', $joined);
        $this->assertStringNotContainsString(' turns', $joined);
    }

    public function testCardTruncationKeepsValidUtf8ForMultibyteTaskSummary(): void
    {
        $box = "\u{2500}";
        $this->assertTrue(mb_check_encoding($box, 'UTF-8'));
        $task = str_repeat($box, 160);
        $progress = [
            'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_utf8', 'task_summary' => $task, 'agent_run_id' => 'child-run-utf8',
            'model' => 'test/model', 'reasoning' => 'medium',
            'turn_no' => 1, 'llm_step_count' => 1, 'elapsed_ms' => 1000,
            'assistant_excerpt' => str_repeat($box, 260),
        ];
        $block = new TranscriptBlock(
            id: 'tool_result_utf8',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: 'run1',
            seq: 1,
            text: '',
            meta: ['tool_name' => 'subagent', 'subagent_progress' => $this->snapshot($progress)],
            streaming: true,
        );

        $joined = implode("\n", $this->renderBlockLines($block));
        $this->assertTrue(mb_check_encoding($joined, 'UTF-8'));
        $this->assertStringContainsString('Task '.$box.$box, $joined);
        $this->assertStringContainsString('…', $joined);
    }

    public function testFooterRendersSingularLlmStepWithoutTurnLabel(): void
    {
        $progress = [
            'status' => 'completed', 'agent_name' => 'scout',
            'artifact_id' => 'agent_one', 'task_summary' => 'one step', 'agent_run_id' => 'child-run-1',
            'turn_no' => 99, 'llm_step_count' => 1,
            'input_tokens' => 100, 'output_tokens' => 20,
            'model' => 'deepseek/deepseek-v4-flash',
            'reasoning' => 'medium',
        ];
        $block = new TranscriptBlock(
            id: 'tool_result_one_step',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: 'run1',
            seq: 1,
            text: '',
            meta: ['tool_name' => 'subagent', 'subagent_progress' => $this->snapshot($progress)],
        );
        $joined = implode("\n", $this->renderBlockLines($block));
        $this->assertStringContainsString('1 LLM step', $joined);
        $this->assertStringNotContainsString('LLM steps', $joined);
        $this->assertStringNotContainsString('99 turns', $joined);
        $this->assertStringNotContainsString(' turns', $joined);
    }

    public function testRendersRichSingleProgressCardWithoutLastPrefixOnRecentTools(): void
    {
        $progress = [
            'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_01HX', 'agent_run_id' => 'run-child-abc', 'agent_id' => 'otter-4821',
            'task_summary' => 'inspect runtime events', 'turn_no' => 17,
            'elapsed_ms' => 139000, 'tool_count' => 38, 'total_tokens' => 49000,
            'input_tokens' => 35000, 'output_tokens' => 14000, 'reasoning_tokens' => 584000,
            'cost' => 0.0104,
            'model' => 'deepseek/deepseek-v4-flash',
            'reasoning' => 'high',
            'artifact_path' => 'artifacts/agents/agent_01HX',
            'recent_tools' => [
                'read: path="RuntimeEventMapper.php"',
                'bash: command="castor test"',
                'edit: path="RuntimeEventMapper.php"',
            ],
            'assistant_excerpt' => 'Found the projection hook.',
        ];
        $block = new TranscriptBlock(
            id: 'tool_result_tc1', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: '', meta: ['tool_name' => 'subagent', 'subagent_progress' => $this->snapshot($progress)], streaming: true,
        );
        $joined = implode("\n", $this->renderBlockLines($block));
        $this->assertStringContainsString('● scout [running]', $joined);
        $this->assertStringContainsString('38 tools', $joined);
        $this->assertStringContainsString('49k tok', $joined);
        $this->assertStringContainsString('2m19s', $joined);
        $this->assertStringContainsString('agent_id otter-4821 · Artifact artifacts/agents/agent_01HX', $joined);
        // The card names the child by agent_id; its run UUID stays internal.
        $this->assertStringNotContainsString('run-child-abc', $joined);
        $this->assertStringContainsString('› edit: path="RuntimeEventMapper.php"', $joined);
        $this->assertStringNotContainsString('› read: path="RuntimeEventMapper.php"', $joined);
        $this->assertStringNotContainsString('› bash: command="castor test"', $joined);
        $this->assertStringNotContainsString('Found the projection hook.', $joined);
        $this->assertStringNotContainsString('Last read:', $joined);
        $this->assertStringContainsString('in:35k', $joined);
        $this->assertStringContainsString('deepseek/deepseek-v4-flash (reasoning: high)', $joined);
        $this->assertStringContainsString('/agents-live', $joined);
    }

    public function testSingleProgressCardKeepsFixedHeightAcrossLifecycleUpdates(): void
    {
        $base = [
            'agent_name' => 'scout',
            'artifact_id' => 'agent_stable', 'agent_run_id' => 'run-stable',
            'task_summary' => 'Inspect runtime events', 'model' => 'test/model', 'reasoning' => 'medium',
        ];
        $snapshots = [
            array_merge($base, ['status' => 'starting']),
            array_merge($base, [
                'status' => 'running', 'active_tool' => 'read: path="one.php"',
                'recent_tools' => ['read: path="old.php"'], 'tool_count' => 1,
                'llm_step_count' => 1, 'input_tokens' => 100, 'latest_input_tokens' => 100,
                'context_window' => 1000,
            ]),
            array_merge($base, [
                'status' => 'running', 'active_tool' => 'bash: command="castor test"',
                'recent_tools' => ['read: path="old.php"', 'read: path="one.php"'], 'tool_count' => 2,
                'llm_step_count' => 2, 'input_tokens' => 200, 'output_tokens' => 20,
                'latest_input_tokens' => 200, 'context_window' => 1000,
            ]),
            array_merge($base, ['status' => 'waiting_human', 'recent_tools' => ['ask_human: confirm'], 'tool_count' => 3]),
            array_merge($base, ['status' => 'completed', 'recent_tools' => ['read: path="final.php"'], 'tool_count' => 4]),
            array_merge($base, ['status' => 'failed', 'recent_tools' => ['bash: command="failed"'], 'tool_count' => 4]),
            array_merge($base, ['status' => 'cancelled', 'tool_count' => 4]),
        ];

        $heights = [];
        foreach ($snapshots as $index => $progress) {
            $block = new TranscriptBlock(
                id: 'tool_result_stable_'.$index,
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: 'run1',
                seq: $index + 1,
                text: '',
                meta: ['tool_name' => 'subagent', 'subagent_progress' => $this->snapshot($progress)],
                streaming: $index < \count($snapshots) - 1,
            );
            $heights[] = \count($this->renderBlockLines($block));
        }

        $this->assertSame([9, 9, 9, 9, 9, 9, 9], $heights);
    }

    public function testWhitespaceOnlyTaskSummaryUsesReservedRow(): void
    {
        $progress = [
            'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_whitespace', 'agent_run_id' => 'run-whitespace',
            'task_summary' => " \t\n ", 'model' => 'test/model', 'reasoning' => 'medium',
        ];
        $block = new TranscriptBlock(
            id: 'tool_result_whitespace', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: '', meta: ['tool_name' => 'subagent', 'subagent_progress' => $this->snapshot($progress)], streaming: true,
        );
        $plain = preg_replace('/\x1b\[[0-9;]*m/', '', implode("\n", $this->renderBlockLines($block))) ?? '';

        $this->assertStringNotContainsString('Task ', $plain);
        $this->assertCount(9, $this->renderBlockLines($block));
    }

    #[DataProvider('terminalStatuses')]
    public function testTerminalSingleCardKeepsCompactToolsTokensElapsedSummary(string $status): void
    {
        $progress = [
            'status' => $status, 'agent_name' => 'scout',
            'artifact_id' => 'agent_01HX', 'agent_run_id' => 'run-child-abc',
            'task_summary' => 'inspect runtime events', 'turn_no' => 17,
            'elapsed_ms' => 139000, 'tool_count' => 38, 'total_tokens' => 49000,
            'input_tokens' => 35000, 'output_tokens' => 14000, 'reasoning_tokens' => 584000,
            'cost' => 0.0104,
            'model' => 'deepseek/deepseek-v4-flash',
            'reasoning' => 'high',
            'artifact_path' => 'artifacts/agents/agent_01HX',
        ];
        $block = new TranscriptBlock(
            id: 'tool_result_completed_summary', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: '', meta: ['tool_name' => 'subagent', 'subagent_progress' => $this->snapshot($progress)],
        );
        $joined = implode("\n", $this->renderBlockLines($block));
        $this->assertStringContainsString('scout ['.$status.']', $joined);
        $this->assertStringContainsString('38 tools', $joined);
        $this->assertStringContainsString('49k tok', $joined);
        $this->assertStringContainsString('2m19s', $joined);
        $this->assertStringContainsString('deepseek/deepseek-v4-flash (reasoning: high)', $joined);
    }

    #[DataProvider('subsecondDurations')]
    public function testSubsecondSummaryMatchesPlainText(int $milliseconds, string $expected): void
    {
        $snapshot = $this->snapshot([
            'status' => 'completed', 'agent_name' => 'scout',
            'artifact_id' => 'agent_ms', 'agent_run_id' => 'run-child-ms',
            'task_summary' => 'Read file', 'model' => 'test/model', 'reasoning' => 'medium',
            'elapsed_ms' => $milliseconds,
        ]);
        $block = new TranscriptBlock(
            id: 'tool_result_ms', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: '', meta: ['tool_name' => 'subagent', 'subagent_progress' => $snapshot],
        );
        $this->assertStringContainsString(' · '.$expected, implode("\n", $this->renderBlockLines($block)));
        $this->assertStringContainsString(' | '.$expected, new SubagentProgressDisplayFormatter()->format($snapshot));
    }

    public static function subsecondDurations(): iterable
    {
        yield [0, '0ms'];
        yield [123, '123ms'];
        yield [999, '999ms'];
        yield [1000, '1s'];
    }

    public function testRendersWaitingHumanNeedsInputCard(): void
    {
        $progress = [
            'status' => 'waiting_human', 'agent_name' => 'scout',
            'artifact_id' => 'agent_wait', 'task_summary' => 'approve edit', 'agent_run_id' => 'child-run-1', 'model' => 'test/model', 'reasoning' => 'medium', 'turn_no' => 2,
        ];
        $block = new TranscriptBlock(
            id: 'tool_result_wait', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: '', meta: ['tool_name' => 'subagent', 'subagent_progress' => $this->snapshot($progress)],
        );
        $joined = implode("\n", $this->renderBlockLines($block));
        $this->assertStringContainsString('⚠ scout [needs input]', $joined);
        $this->assertStringContainsString('Ctrl+\\', $joined);
    }

    public static function terminalStatuses(): iterable
    {
        yield ['completed'];
        yield ['failed'];
        yield ['cancelled'];
    }

    public function testMultilineTaskSummaryDoesNotEscapeCardRail(): void
    {
        $task = "You are a scout. Complete the following steps:\n\n1. Use `read` to list docs\n2. Summarize";
        $progress = [
            'status' => 'waiting_human', 'agent_name' => 'scout',
            'artifact_id' => 'agent_a70', 'task_summary' => $task, 'turn_no' => 1, 'agent_run_id' => 'child-run-1', 'model' => 'test/model', 'reasoning' => 'medium',
        ];
        $block = new TranscriptBlock(
            id: 'tool_result_multiline_task', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: '', meta: ['tool_name' => 'subagent', 'subagent_progress' => $this->snapshot($progress)],
        );
        $joined = implode("\n", $this->renderBlockLines($block));
        $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $joined) ?? $joined;
        $this->assertStringNotContainsString("\n\n1. Use", $plain);
        $this->assertStringContainsString('1. Use', $plain);
        $this->assertStringContainsString('│ Task ', $plain);
        $this->assertStringContainsString('╰─', $plain);
        $this->assertStringNotContainsString('Handoff', $plain);
        $this->assertStringNotContainsString('Ctrl+O to expand handoff', $plain);
    }

    public function testTerminalExpandHandoffHintIsRailAlignedBeforeBottomBorder(): void
    {
        $progress = [
            'status' => 'completed', 'agent_name' => 'scout',
            'artifact_id' => 'agent_done', 'task_summary' => 'task', 'agent_run_id' => 'child-run-1', 'model' => 'test/model', 'reasoning' => 'medium', 'turn_no' => 3,
        ];
        $handoff = "# Handoff title\n\nUnique handoff body.\n\n- bullet one\n- bullet two\n- bullet three\n- bullet four\n- bullet five\n- bullet six\n- bullet seven\n- bullet eight\n- bullet nine";
        $block = new TranscriptBlock(
            id: 'tool_result_tc_hint', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: 'fallback', meta: [
                'tool_name' => 'subagent',
                'subagent_progress' => $this->snapshot($progress),
                'details' => ['handoff_markdown' => $handoff],
            ],
        );
        $joined = implode("\n", $this->renderBlockLines($block, previewLines: 3));
        $plain = preg_replace('/\x1b\[[0-9;]*m/', '', $joined) ?? $joined;
        $this->assertStringContainsString('│ Ctrl+O to expand handoff', $plain);
        $posHint = strpos($plain, '│ Ctrl+O to expand handoff');
        $posBottom = strrpos($plain, '╰─');
        $this->assertNotFalse($posHint);
        $this->assertNotFalse($posBottom);
        $this->assertLessThan($posBottom, $posHint);
    }

    public function testActiveProgressWithResultTextDoesNotRenderHandoffSection(): void
    {
        $progress = [
            'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_run', 'task_summary' => 'task', 'agent_run_id' => 'child-run-1', 'model' => 'test/model', 'reasoning' => 'medium', 'turn_no' => 1,
        ];
        $handoff = "# Premature handoff\n\nShould not show while running.";
        $block = new TranscriptBlock(
            id: 'tool_result_running_handoff', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: '', meta: [
                'tool_name' => 'subagent',
                'subagent_progress' => $this->snapshot($progress),
                'details' => ['handoff_markdown' => $handoff],
            ],
            streaming: true,
        );
        $joined = implode("\n", $this->renderBlockLines($block));
        $this->assertStringContainsString('scout [running]', $joined);
        $this->assertStringNotContainsString('Handoff', $joined);
        $this->assertStringNotContainsString('Ctrl+O to expand handoff', $joined);
        $this->assertStringNotContainsString('Premature handoff', $joined);
    }

    public function testWaitingHumanWithResultTextDoesNotRenderHandoffSection(): void
    {
        $progress = [
            'status' => 'waiting_human', 'agent_name' => 'scout',
            'artifact_id' => 'agent_wait', 'task_summary' => 'approve', 'agent_run_id' => 'child-run-1', 'model' => 'test/model', 'reasoning' => 'medium', 'turn_no' => 2,
        ];
        $block = new TranscriptBlock(
            id: 'tool_result_wait_handoff', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: '', meta: [
                'tool_name' => 'subagent',
                'subagent_progress' => $this->snapshot($progress),
                'result' => "# Draft handoff\n\nNot terminal yet.",
            ],
            streaming: true,
        );
        $joined = implode("\n", $this->renderBlockLines($block));
        $this->assertStringContainsString('needs input', $joined);
        $this->assertStringNotContainsString('Ctrl+O to expand handoff', $joined);
        $this->assertStringNotContainsString('Draft handoff', $joined);
    }

    public function testRendersTerminalWidgetWithMarkdownHandoffPreview(): void
    {
        $progress = [
            'status' => 'completed', 'agent_name' => 'scout',
            'artifact_id' => 'agent_done', 'task_summary' => 'task', 'agent_run_id' => 'child-run-1', 'model' => 'test/model', 'reasoning' => 'medium', 'turn_no' => 3,
            'artifact_path' => 'artifacts/agents/agent_done',
        ];
        $handoff = "# Handoff title\n\nUnique handoff body.\n\n- bullet one\n- bullet two\n- bullet three\n- bullet four\n- bullet five\n- bullet six\n- bullet seven\n- bullet eight\n- bullet nine";
        $block = new TranscriptBlock(
            id: 'tool_result_tc', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: 'fallback', meta: [
                'tool_name' => 'subagent',
                'subagent_progress' => $this->snapshot($progress),
                'subagent_final' => true,
                'details' => ['handoff_markdown' => $handoff],
            ],
            streaming: false,
        );
        $joined = implode("\n", $this->renderBlockLines($block, previewLines: 3));
        $this->assertStringContainsString('✓ scout [completed]', $joined);
        $this->assertStringContainsString('Handoff', $joined);
        $this->assertStringNotContainsString('│ Handoff', $joined);
        $this->assertStringContainsString('Handoff title', $joined);
        $this->assertStringContainsString('Unique handoff body', $joined);
        $this->assertStringContainsString('more line', $joined);
        $this->assertStringContainsString('Ctrl+O to expand handoff', $joined);
        $this->assertStringContainsString('agent_retrieve', $joined);
        $this->assertStringNotContainsString('bullet nine', $joined);
    }

    public function testCollapsedHandoffEllipsisKeepsItalicAnsiAsSiblingWidget(): void
    {
        $progress = [
            'status' => 'completed', 'agent_name' => 'scout',
            'artifact_id' => 'agent_done', 'task_summary' => 'task', 'agent_run_id' => 'child-run-1', 'model' => 'test/model', 'reasoning' => 'medium', 'turn_no' => 3,
            'artifact_path' => 'artifacts/agents/agent_done',
        ];
        $handoff = "# Handoff title\n\nUnique handoff body.\n\n- bullet one\n- bullet two\n- bullet three\n- bullet four\n- bullet five\n- bullet six\n- bullet seven\n- bullet eight\n- bullet nine";
        $block = new TranscriptBlock(
            id: 'tool_result_tc_italic', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: 'fallback', meta: [
                'tool_name' => 'subagent',
                'subagent_progress' => $this->snapshot($progress),
                'subagent_final' => true,
                'details' => ['handoff_markdown' => $handoff],
            ],
            streaming: false,
        );

        $joined = implode("\n", $this->renderBlockLines($block, previewLines: 3));
        $this->assertMatchesRegularExpression(
            '/\x1b\[3m(?:\x1b\[[0-9;]*m)*… \d+ more lines?/',
            $joined,
            'Collapsed handoff ellipsis must keep italic ANSI outside MarkdownWidget',
        );
        $this->assertStringContainsString('… ', preg_replace('/\x1b\[[0-9;]*m/', '', $joined) ?? $joined);
    }

    public function testExpandedHandoffShowsFullMarkdownBody(): void
    {
        $progress = [
            'status' => 'completed', 'agent_name' => 'scout',
            'artifact_id' => 'agent_done', 'task_summary' => 'task', 'agent_run_id' => 'child-run-1', 'model' => 'test/model', 'reasoning' => 'medium', 'turn_no' => 3,
        ];
        $handoff = "line0\nline1\nline2\nline3\nline4\nline5\nline6\nline7\nline8\nline9";
        $block = new TranscriptBlock(
            id: 'tool_result_expand', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: '', meta: [
                'tool_name' => 'subagent',
                'subagent_progress' => $this->snapshot($progress),
                'details' => ['handoff_markdown' => $handoff],
            ],
        );
        $joined = implode("\n", $this->renderBlockLines($block, previewLines: 2, expanded: true));
        $this->assertStringContainsString('line9', $joined);
        $this->assertStringNotContainsString('more line', $joined);
        $this->assertStringNotContainsString('Ctrl+O to expand handoff', $joined);
    }

    public function testSubagentResultRendererSupportsMetaOnly(): void
    {
        $renderer = new SubagentResultRenderer(new MarkdownRenderSupport());
        $block = new TranscriptBlock(
            id: 'tr',
            kind: TranscriptBlockKindEnum::ToolResult,
            runId: 'r',
            seq: 0,
            text: '',
            meta: ['details' => ['handoff_markdown' => 'handoff']],
        );
        $this->assertTrue($renderer->supports($block));
        $this->assertFalse($renderer->supports($block->with(meta: ['tool_name' => 'subagent'])));
    }

    public function testChildTranscriptCardContextUsageContract(): void
    {
        $base = [
            'status' => 'completed', 'agent_name' => 'scout',
            'artifact_id' => 'agent_ctx', 'agent_run_id' => 'child-run-ctx',
            'task_summary' => 'Context stats', 'reasoning' => 'medium', 'turn_no' => 3,
            'input_tokens' => 35000, 'output_tokens' => 14000,
        ];

        $canonical = array_merge($base, ChildContextStatisticsFixture::progressPayloadOverrides());
        $plainCanonical = $this->plainRenderedSubagentCard($canonical);
        $this->assertStringContainsString(ChildContextStatisticsFixture::TRANSCRIPT_CTX_LINE, $plainCanonical);

        $missingLatest = array_merge($base, ['model' => ChildContextStatisticsFixture::MODEL]);
        $plainMissingLatest = $this->plainRenderedSubagentCard($missingLatest);
        $this->assertStringNotContainsString('CTX ', $plainMissingLatest, 'Missing latest_input_tokens must not fabricate a CTX line');
        $this->assertDoesNotMatchRegularExpression('/\b\d+%\s+\d/', $plainMissingLatest, 'Missing latest tokens must not show a context percentage');

        // Canonical progress always carries model; CTX still requires latest tokens + window.
        $missingWindow = array_merge($base, ChildContextStatisticsFixture::progressPayloadOverridesMissingContextWindow());
        $plainMissingWindow = $this->plainRenderedSubagentCard($missingWindow);
        $this->assertStringNotContainsString('CTX ', $plainMissingWindow, 'Missing context_window must not fabricate a CTX line');
        $this->assertDoesNotMatchRegularExpression('/\b\d+%\s+\d/', $plainMissingWindow);

        $unresolvableModelWithWindow = array_merge($base, ChildContextStatisticsFixture::progressPayloadOverridesUnresolvableModelWithWindow());
        $plainUnresolvableWithWindow = $this->plainRenderedSubagentCard($unresolvableModelWithWindow);
        $this->assertStringContainsString(ChildContextStatisticsFixture::TRANSCRIPT_CTX_LINE, $plainUnresolvableWithWindow, 'Explicit context_window must format CTX even when model is not catalog-resolvable');

        $unresolvableNoWindow = array_merge($base, ChildContextStatisticsFixture::progressPayloadOverridesWithLatestInput(
            ChildContextStatisticsFixture::LATEST_INPUT_TOKENS,
            'unknown-provider/no-context-window',
            0,
        ));
        unset($unresolvableNoWindow['context_window']);
        $plainUnresolvableNoWindow = $this->plainRenderedSubagentCard($unresolvableNoWindow);
        $this->assertStringNotContainsString('CTX ', $plainUnresolvableNoWindow, 'Without context_window, unresolvable model must not fabricate CTX');
    }

    /**
     * @param array<string, mixed> $progress
     */
    private function plainRenderedSubagentCard(array $progress): string
    {
        $block = new TranscriptBlock(
            id: 'tool_result_ctx', kind: TranscriptBlockKindEnum::ToolResult, runId: 'run1', seq: 1,
            text: '', meta: ['tool_name' => 'subagent', 'subagent_progress' => $this->snapshot($progress)],
        );
        $joined = implode("\n", $this->renderBlockLines($block));

        return preg_replace('/\x1b\[[0-9;]*m/', '', $joined) ?? $joined;
    }

    /**
     * @param array<string, mixed> $progress
     */
    private function snapshot(array $progress): SubagentProgressSnapshotDTO
    {
        $snapshot = SubagentProgressSerializerTestSupport::denormalizer()->denormalize(
            $progress,
            SubagentProgressSnapshotDTO::class,
        );
        $this->assertInstanceOf(SubagentProgressSnapshotDTO::class, $snapshot);
        $violations = SubagentProgressSerializerTestSupport::validator()->validate($snapshot);
        $this->assertSame(0, $violations->count());

        return $snapshot;
    }

    /**
     * @return list<string>
     */
    private function renderBlockLines(
        TranscriptBlock $block,
        int $previewLines = 8,
        bool $expanded = false,
        int $width = 120,
    ): array {
        $displayConfig = new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: $previewLines));
        $displayState = new TranscriptDisplayState(previewableBlocksExpanded: $expanded);
        $factory = new TranscriptBlockWidgetFactory(
            displayConfig: $displayConfig,
            displayState: $displayState,
        );
        $theme = $this->theme();
        $root = new ContainerWidget();
        $root->add($factory->buildWidget($block, $theme));

        return (new Renderer())->renderFrame($root, max($width, 1), 24)->toArray();
    }

    private function theme(): DefaultTheme
    {
        return new DefaultTheme(new ThemePalette('test', [
            'accent' => 'cyan',
            'success' => 'green',
            'warning' => 'yellow',
            'error' => 'red',
            'muted' => '#888',
            'border_accent' => 'bright_cyan',
            'border_muted' => '#666',
            'tool_output' => 'white',
            'tool_title' => 'bright_white',
        ]));
    }
}
