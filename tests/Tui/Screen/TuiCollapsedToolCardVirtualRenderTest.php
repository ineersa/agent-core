<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Screen;

use Ineersa\CodingAgent\Config\TuiTranscriptConfig;
use Ineersa\CodingAgent\Config\TuiTranscriptPreviewsConfig;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlock;
use Ineersa\CodingAgent\Runtime\Projection\TranscriptBlockKindEnum;
use Ineersa\Tui\Listener\PreviewExpansionInputListener;
use Ineersa\Tui\Runtime\TuiSessionState;
use Ineersa\Tui\Tests\Support\TuiRuntimeContextBuilderTrait;
use Ineersa\Tui\Tests\Support\VirtualTuiHarness;
use Ineersa\Tui\Theme\ThemeColorEnum;
use Ineersa\Tui\Theme\ThemePalette;
use Ineersa\Tui\Transcript\TranscriptDisplayState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Virtual product proof for collapsed tool-card presentation.
 *
 * Test thesis: ChatScreen → TranscriptMountedWidget → TranscriptToolRenderer
 * keeps every argument visible with native terminal wrapping while result bodies
 * use short/hidden previews and Ctrl+O expansion restores full result detail.
 * Exercises the live widget → ScreenBuffer path without tmux.
 */
final class TuiCollapsedToolCardVirtualRenderTest extends TestCase
{
    use TuiRuntimeContextBuilderTrait;

    private const string SESSION_ID = 'virtual-collapsed-tool-cards';

    /** @return iterable<string, array{string, bool}> */
    public static function failedToolCards(): iterable
    {
        yield 'bash exchange' => ['bash', false];
        yield 'generic exchange' => ['code_mode', false];
        yield 'skill read' => ['read', true];
    }

    #[Test]
    #[DataProvider('failedToolCards')]
    public function failedOutputUsesBoundedPreviewAndCtrlOTogglesFullResult(string $toolName, bool $skill): void
    {
        $body = "Command failed with exit code 1.\n".implode("\n", array_map(
            static fn (int $n): string => 'failure-output-line-'.$n,
            range(0, 9),
        ));
        $state = new TuiSessionState(self::SESSION_ID);
        $state->transcriptDisplayState = new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false);
        $meta = ['tool_call_id' => 'failed-call', 'tool_name' => $toolName];
        if ($skill) {
            $meta['skill_name'] = 'test-skill';
        }
        $blocks = [
            new TranscriptBlock(
                id: 'failed-call', kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID, seq: 1, text: $toolName,
                meta: [...$meta, 'arguments' => ['command' => 'exit 1', 'path' => 'example.txt']],
            ),
            new TranscriptBlock(
                id: 'failed-result', kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID, seq: 2, text: $toolName,
                meta: [...$meta, 'is_error' => true, 'result' => $body],
            ),
        ];
        foreach ($blocks as $block) {
            $state->appendTranscriptBlock($block);
        }
        $harness = new VirtualTuiHarness(
            rows: 50,
            sessionId: self::SESSION_ID,
            palette: new ThemePalette('failed-tool', [ThemeColorEnum::Error->value => '#ff3366']),
            displayState: $state->transcriptDisplayState,
        );
        $context = $this->buildTuiContext()->withTui($harness->tui())->withScreen($harness->screen())
            ->withState($state)->build();
        (new PreviewExpansionInputListener())->register($context);
        $harness->screen()->setTranscriptBlocks($state->transcript);
        $harness->screen()->setWorkingVisible(false);

        try {
            $harness->startInputLoop();
            $visible = 'bash' === $toolName ? 'failure-output-line-9' : 'Command failed with exit code 1.';
            $hidden = 'bash' === $toolName ? 'failure-output-line-0' : 'failure-output-line-9';
            $collapsed = $harness->plainScreenText();
            $this->assertStringContainsString($visible, $collapsed);
            $this->assertStringNotContainsString($hidden, $collapsed);
            $this->assertStringContainsString('7 '.('bash' === $toolName ? 'earlier' : 'more').' lines', $collapsed);
            $this->assertStringContainsString("\x1b[38;2;255;51;102m", $harness->ansiOutput());

            $harness->sendInput("\x0f");
            $expanded = $harness->plainScreenText();
            $this->assertTrue($state->transcriptDisplayState->previewableBlocksExpanded);
            $this->assertSame(1, substr_count($expanded, 'Command failed with exit code 1.'));
            foreach (range(0, 9) as $n) {
                $this->assertSame(1, substr_count($expanded, 'failure-output-line-'.$n));
            }

            $harness->sendInput("\x0f");
            $this->assertFalse($state->transcriptDisplayState->previewableBlocksExpanded);
            $collapsedAgain = $harness->plainScreenText();
            $this->assertStringContainsString($visible, $collapsedAgain);
            $this->assertStringNotContainsString($hidden, $collapsedAgain);
        } finally {
            $harness->stopInputLoop();
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function backgroundAgentCalls(): iterable
    {
        yield 'compact launch' => ['subagent', true];
        yield 'ordinary launch' => ['subagent', false];
        yield 'ordinary resume' => ['agent_resume', false];
    }

    #[Test]
    #[DataProvider('backgroundAgentCalls')]
    public function backgroundAgentKeepsTaskBehindDetailsFromFirstFrame(string $tool, bool $compact): void
    {
        $display = new TranscriptDisplayState(compactGroups: $compact);
        $harness = new VirtualTuiHarness(columns: 80, displayState: $display);
        $meta = ['tool_call_id' => 'launch', 'tool_name' => $tool];
        $target = 'subagent' === $tool ? ['agent' => 'auditor'] : ['agent_id' => 'otter-4821'];
        $arguments = [...$target, 'task' => str_repeat('Audit the renderer. ', 50), 'backgrounded' => true];
        $call = new TranscriptBlock('call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 1, $tool, [...$meta, 'arguments' => $arguments]);
        $running = new TranscriptBlock('result', TranscriptBlockKindEnum::ToolResult, self::SESSION_ID, 2, 'Running…', $meta, streaming: true);
        $ack = $running->with(text: 'Accepted', streaming: false, meta: [...$meta, 'backgrounded' => true]);

        $frames = [
            [[$call], 'pending'],
            [[$call, $running], 'pending'],
            [[$call, $ack], 'backgrounded'],
        ];
        foreach ($frames as [$blocks, $status]) {
            $harness->screen()->setTranscriptBlocks($blocks);
            $screen = $harness->plainScreenText();
            $this->assertStringNotContainsString('Audit the renderer', $screen);
            $this->assertStringContainsString($tool.' · '.$status, $screen);
            $this->assertStringContainsString('Ctrl+O for details', $screen);
        }

        $display->previewableBlocksExpanded = true;
        $harness->screen()->setTranscriptBlocks([$call, $ack]);
        $this->assertStringContainsString('Audit the renderer', $harness->plainScreenText());
    }

    #[Test]
    public function foregroundAgentStillShowsItsTaskInTheOrdinaryTranscript(): void
    {
        $harness = new VirtualTuiHarness();
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock('call', TranscriptBlockKindEnum::ToolCall, self::SESSION_ID, 1, 'subagent', [
                'tool_name' => 'subagent', 'tool_call_id' => 'launch',
                'arguments' => ['agent' => 'scout', 'task' => 'Inspect the renderer'],
            ]),
        ]);
        $this->assertStringContainsString('Inspect the renderer', $harness->plainScreenText());
    }

    #[Test]
    public function steerCardNamesItsTargetChildByAgentId(): void
    {
        $meta = ['tool_call_id' => 'steer-call', 'tool_name' => 'agent_steer'];
        $harness = new VirtualTuiHarness(sessionId: self::SESSION_ID, displayState: new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false));
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'steer-call', kind: TranscriptBlockKindEnum::ToolCall, runId: self::SESSION_ID, seq: 1, text: 'agent_steer',
                meta: [...$meta, 'arguments' => ['text' => 'Focus on the parser', 'agent_id' => 'otter-4821']],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $this->assertStringContainsString('agent_steer → child otter-4821', $harness->plainScreenText());
    }

    #[Test]
    public function collapsedReadShowsAllArgsAndHidesSuccessfulResult(): void
    {
        $body = implode("\n", [
            '1|secret-line-a',
            '2|secret-line-b',
            '3|secret-line-c',
        ]);
        $displayState = new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false);
        $blocks = $this->readExchangeBlocks($body);
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            displayConfig: new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 8)),
            displayState: $displayState,
        );
        $harness->screen()->setTranscriptBlocks($blocks);
        $harness->screen()->setWorkingVisible(false);

        $collapsed = $harness->plainScreenText();
        $this->assertStringContainsString('path: src/Example.php', $collapsed);
        $this->assertStringContainsString('offset: 10', $collapsed);
        $this->assertStringContainsString('limit: 20', $collapsed);
        $this->assertStringContainsString('nested: { keep: hidden-until-expand }', $collapsed);
        $this->assertStringNotContainsString('secret-line-a', $collapsed);
        $this->assertStringNotContainsString('secret-line-c', $collapsed);

        $displayState->previewableBlocksExpanded = true;
        $harness->screen()->setTranscriptBlocks($blocks);
        $expanded = $harness->plainScreenText();
        $this->assertStringContainsString('nested: { keep: hidden-until-expand }', $expanded);
        $this->assertStringContainsString('secret-line-a', $expanded);
        $this->assertStringContainsString('secret-line-c', $expanded);
    }

    #[Test]
    public function collapsedBashShowsStyledCommandAndBoundedTail(): void
    {
        $body = implode("\n", [
            'bash_line_0',
            'bash_line_1',
            'bash_line_2',
            'bash_line_3',
            'bash_line_4',
            'bash_line_5',
        ]);
        $palette = new ThemePalette('virtual-collapsed-bash', [
            ThemeColorEnum::MarkdownCode->value => '#00ffff',
            ThemeColorEnum::ToolOutput->value => '#39ff14',
            ThemeColorEnum::Muted->value => '#718096',
            ThemeColorEnum::Text->value => '',
        ]);
        $displayState = new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false);
        $blocks = [
            new TranscriptBlock(
                id: 'tc-bash',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'bash',
                meta: [
                    'tool_call_id' => 'call-bash',
                    'tool_name' => 'bash',
                    'arguments' => [
                        'command' => "echo one\necho two",
                        'cwd' => '/tmp',
                    ],
                ],
            ),
            new TranscriptBlock(
                id: 'tr-bash',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 2,
                text: 'bash',
                meta: [
                    'tool_call_id' => 'call-bash',
                    'tool_name' => 'bash',
                    'result' => $body,
                    'is_error' => false,
                ],
            ),
        ];
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            palette: $palette,
            displayConfig: new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 8)),
            displayState: $displayState,
        );
        $harness->screen()->setTranscriptBlocks($blocks);
        $harness->screen()->setWorkingVisible(false);

        $collapsed = $harness->plainScreenText();
        $collapsedAnsi = $harness->ansiOutput();
        $this->assertStringContainsString('$ echo one ⏎ echo two', $collapsed);
        $this->assertStringContainsString('cwd: /tmp', $collapsed);
        $this->assertStringContainsString('bash_line_5', $collapsed);
        $this->assertStringContainsString('bash_line_3', $collapsed);
        $this->assertStringNotContainsString('bash_line_0', $collapsed);
        $this->assertStringContainsString('earlier line', $collapsed);
        $this->assertMatchesRegularExpression(
            '/echo one ⏎ echo two[\s\S]*?\n\s*\n[\s\S]*?bash_line_/',
            $collapsed,
            'Collapsed bash must separate command args from result body',
        );
        $this->assertMatchesRegularExpression(
            '/\x1b\[38;2;0;255;255m\$ echo one ⏎ echo two/',
            $collapsedAnsi,
            'Collapsed bash command must use MarkdownCode styling',
        );

        $displayState->previewableBlocksExpanded = true;
        $harness->screen()->setTranscriptBlocks($blocks);
        $expanded = $harness->plainScreenText();
        $this->assertStringContainsString('command:', $expanded);
        $this->assertStringContainsString('cwd:', $expanded);
        $this->assertStringContainsString('bash_line_0', $expanded);
        $this->assertStringContainsString('bash_line_5', $expanded);
        $this->assertStringNotContainsString('earlier line', $expanded);
    }

    #[Test]
    public function collapsedGenericToolShowsEveryArgumentAndShortResultHead(): void
    {
        $resultBody = implode("\n", [
            'status: moved',
            'from: TODO',
            'to: IN-PROGRESS',
            'notes: keep this line collapsed away',
            'extra: still collapsed away',
        ]);
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            displayConfig: new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 8)),
            displayState: new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false),
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc-move',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'move_task',
                meta: [
                    'tool_call_id' => 'call-move',
                    'tool_name' => 'move_task',
                    'arguments' => [
                        'task' => '2026-09-04-reduce-collapsed-tui-tool-call-clutter',
                        'from' => 'TODO',
                        'to' => 'IN-PROGRESS',
                        'payload' => [
                            'nested' => ['keep' => 'visible'],
                            'blob' => str_repeat('x', 40),
                        ],
                        'notes' => "line1\nline2\nline3\nline4",
                        'long' => str_repeat('wrapped argument ', 10).'argument-tail-marker',
                    ],
                ],
            ),
            new TranscriptBlock(
                id: 'tr-move',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 2,
                text: 'move_task',
                meta: [
                    'tool_call_id' => 'call-move',
                    'tool_name' => 'move_task',
                    'result' => $resultBody,
                    'is_error' => false,
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $collapsed = $harness->plainScreenText();
        $this->assertStringContainsString('task:', $collapsed);
        $this->assertStringContainsString('from: TODO', $collapsed);
        $this->assertStringContainsString('to: IN-PROGRESS', $collapsed);
        $this->assertStringContainsString('payload: { nested: { keep: visible }, blob:', $collapsed);
        $this->assertStringContainsString('notes: "line1\\nline2\\nline3\\nline4"', $collapsed);
        $this->assertStringContainsString('argument-tail-marker', $collapsed);
        $this->assertStringContainsString('status: moved', $collapsed);
        $this->assertStringContainsString('from: TODO', $collapsed);
        $this->assertStringContainsString('to: IN-PROGRESS', $collapsed);
        $this->assertStringContainsString('notes: keep this line collapsed away', $collapsed);
        $this->assertStringNotContainsString('extra: still collapsed away', $collapsed);
        $this->assertMatchesRegularExpression(
            '/to: IN-PROGRESS[\s\S]*?\n\s*\n[\s\S]*?status: moved/',
            $collapsed,
            'Collapsed generic tool must separate args from result body',
        );
        $this->assertStringContainsString('… 1 more line', $collapsed);
    }

    #[Test]
    public function genericResultPreviewCountsWrappedTerminalRows(): void
    {
        $harness = new VirtualTuiHarness(
            columns: 50,
            sessionId: self::SESSION_ID,
            displayConfig: new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 8)),
            displayState: new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false),
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc-wrapped-result',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'mcp__wrapped_result',
                meta: [
                    'tool_call_id' => 'call-wrapped-result',
                    'tool_name' => 'mcp__wrapped_result',
                    'arguments' => ['query' => 'all arguments remain visible'],
                ],
            ),
            new TranscriptBlock(
                id: 'tr-wrapped-result',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 2,
                text: 'mcp__wrapped_result',
                meta: [
                    'tool_call_id' => 'call-wrapped-result',
                    'tool_name' => 'mcp__wrapped_result',
                    'result' => implode("\n", [
                        str_repeat('first ', 10).'first-tail',
                        str_repeat('second ', 10).'second-tail',
                        'third-logical-line-hidden',
                    ]),
                    'is_error' => false,
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $collapsed = $harness->plainScreenText();
        $this->assertStringContainsString('first-tail', $collapsed);
        $this->assertStringContainsString('second', $collapsed);
        $this->assertStringContainsString('second-tail', $collapsed);
        $this->assertStringNotContainsString('third-logical-line-hidden', $collapsed);
        $this->assertStringContainsString('… 1 more line', $collapsed);
    }

    #[Test]
    public function successfulEditSummaryUsesDimWhileErrorKeepsErrorColor(): void
    {
        $palette = new ThemePalette('virtual-edit-summary', [
            ThemeColorEnum::Dim->value => '#112233',
            ThemeColorEnum::ToolOutput->value => '#39ff14',
            ThemeColorEnum::Error->value => '#ff3366',
            ThemeColorEnum::DiffAdded->value => '#00ff00',
            ThemeColorEnum::DiffRemoved->value => '#ff0000',
            ThemeColorEnum::Text->value => '',
        ]);
        $patch = "--- a/x\n+++ b/x\n@@\n-old\n+new";
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            palette: $palette,
            displayState: new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false),
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc-edit-ok',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'edit',
                meta: [
                    'tool_call_id' => 'call-edit-ok',
                    'tool_name' => 'edit',
                    'arguments' => ['path' => 'src/Foo.php', 'patch' => $patch],
                ],
            ),
            new TranscriptBlock(
                id: 'tr-edit-ok',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 2,
                text: 'edit',
                meta: [
                    'tool_call_id' => 'call-edit-ok',
                    'tool_name' => 'edit',
                    'result' => "Applied patch to src/Foo.php (13 additions, 3 deletions)\n\nUpdated file context:\n@@ -1 +1 @@\n-old\n+new",
                    'is_error' => false,
                ],
            ),
            new TranscriptBlock(
                id: 'tc-edit-err',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 3,
                text: 'edit',
                meta: [
                    'tool_call_id' => 'call-edit-err',
                    'tool_name' => 'edit',
                    'arguments' => ['path' => 'src/Bar.php', 'patch' => $patch],
                ],
            ),
            new TranscriptBlock(
                id: 'tr-edit-err',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 4,
                text: 'edit',
                meta: [
                    'tool_call_id' => 'call-edit-err',
                    'tool_name' => 'edit',
                    'result' => 'edit failed: conflict while applying patch',
                    'is_error' => true,
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $plain = $harness->plainScreenText();
        $ansi = $harness->ansiOutput();
        $this->assertStringContainsString('Applied patch to src/Foo.php (13 additions, 3 deletions)', $plain);
        $this->assertStringNotContainsString('Updated file context:', $plain);
        $this->assertStringContainsString('edit failed: conflict while applying patch', $plain);
        $this->assertMatchesRegularExpression(
            '/\x1b\[38;2;17;34;51m\s*Applied patch to src\/Foo\.php \(13 additions, 3 deletions\)/',
            $ansi,
            'Successful edit summary must use Dim styling',
        );
        $this->assertDoesNotMatchRegularExpression(
            '/\x1b\[38;2;57;255;20m\s*Applied patch to src\/Foo\.php \(13 additions, 3 deletions\)/',
            $ansi,
            'Successful edit summary must not use ToolOutput styling',
        );
        $this->assertMatchesRegularExpression(
            '/\x1b\[38;2;255;51;102m\s*edit failed: conflict while applying patch/',
            $ansi,
            'Failed edit diagnostics must keep Error styling',
        );
    }

    #[Test]
    public function collapsedConfiguredToolResultLinesOfOneCapsPreviewToOneLine(): void
    {
        $body = implode("\n", [
            'status: moved',
            'from: TODO',
            'to: IN-PROGRESS',
            'notes: keep this line collapsed away',
        ]);
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            displayConfig: new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 1)),
            displayState: new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false),
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tc-move-cap',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'move_task',
                meta: [
                    'tool_call_id' => 'call-move-cap',
                    'tool_name' => 'move_task',
                    'arguments' => [
                        'task' => 'cap-preview',
                        'from' => 'TODO',
                        'to' => 'IN-PROGRESS',
                    ],
                ],
            ),
            new TranscriptBlock(
                id: 'tr-move-cap',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 2,
                text: 'move_task',
                meta: [
                    'tool_call_id' => 'call-move-cap',
                    'tool_name' => 'move_task',
                    'result' => $body,
                    'is_error' => false,
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $collapsed = $harness->plainScreenText();
        $this->assertStringContainsString('status: moved', $collapsed);
        $this->assertDoesNotMatchRegularExpression(
            '/status: moved[\s\S]*from: TODO/',
            $collapsed,
            'Configured tool_result_lines=1 must hide later result lines while collapsed',
        );
        $this->assertDoesNotMatchRegularExpression(
            '/status: moved[\s\S]*to: IN-PROGRESS/',
            $collapsed,
            'Configured tool_result_lines=1 must hide later result lines while collapsed',
        );
        $this->assertStringContainsString('… 3 more lines', $collapsed);
    }

    #[Test]
    public function standaloneCollapsedBashToolResultPutsEarlierEllipsisBeforeTail(): void
    {
        $body = implode("\n", [
            'bash_line_0',
            'bash_line_1',
            'bash_line_2',
            'bash_line_3',
            'bash_line_4',
            'bash_line_5',
        ]);
        $harness = new VirtualTuiHarness(
            sessionId: self::SESSION_ID,
            displayConfig: new TuiTranscriptConfig(previews: new TuiTranscriptPreviewsConfig(toolResultLines: 8)),
            displayState: new TranscriptDisplayState(previewableBlocksExpanded: false, compactGroups: false),
        );
        $harness->screen()->setTranscriptBlocks([
            new TranscriptBlock(
                id: 'tr-bash-standalone',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'bash',
                meta: [
                    'tool_name' => 'bash',
                    'result' => $body,
                    'is_error' => false,
                ],
            ),
        ]);
        $harness->screen()->setWorkingVisible(false);

        $collapsed = $harness->plainScreenText();
        $this->assertMatchesRegularExpression(
            '/… 2 earlier lines[\s\S]*bash_line_2[\s\S]*bash_line_5/',
            $collapsed,
            'Standalone bash ToolResult must place the earlier-lines ellipsis before the tail',
        );
        $this->assertStringNotContainsString('bash_line_0', $collapsed);
        $this->assertDoesNotMatchRegularExpression(
            '/bash_line_5[\s\S]*earlier line/',
            $collapsed,
            'Standalone bash ToolResult must not append the earlier-lines ellipsis after the tail',
        );
    }

    /**
     * @return list<TranscriptBlock>
     */
    private function readExchangeBlocks(string $body): array
    {
        return [
            new TranscriptBlock(
                id: 'tc-read',
                kind: TranscriptBlockKindEnum::ToolCall,
                runId: self::SESSION_ID,
                seq: 1,
                text: 'read',
                meta: [
                    'tool_call_id' => 'call-read',
                    'tool_name' => 'read',
                    'arguments' => [
                        'path' => 'src/Example.php',
                        'offset' => 10,
                        'limit' => 20,
                        'nested' => ['keep' => 'hidden-until-expand'],
                    ],
                ],
            ),
            new TranscriptBlock(
                id: 'tr-read',
                kind: TranscriptBlockKindEnum::ToolResult,
                runId: self::SESSION_ID,
                seq: 2,
                text: 'read',
                meta: [
                    'tool_call_id' => 'call-read',
                    'tool_name' => 'read',
                    'result' => $body,
                    'is_error' => false,
                ],
            ),
        ];
    }
}
