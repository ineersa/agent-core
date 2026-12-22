<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Projection;

use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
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
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class SubagentProgressProjectionTest extends TestCase
{
    private TranscriptProjector $projector;
    private int $seq = 0;

    protected function setUp(): void
    {
        $dispatcher = new EventDispatcher();
        $state = new TranscriptProjectionState();
        $dispatcher->addSubscriber(new ToolProjectionSubscriber(new SubagentProgressDisplayFormatter(), SubagentProgressSerializerTestSupport::denormalizer()));
        $this->projector = new TranscriptProjector($dispatcher, $state);
        $this->seq = 0;
    }

    public function testSubagentProgressCoalescesIntoSingleBlock(): void
    {
        $this->accept('tool_execution.started', [
            'tool_call_id' => 'tc_sub', 'tool_name' => 'subagent',
        ]);

        $progress1 = [
            'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_abc', 'agent_run_id' => 'child-1', 'task_summary' => 'Inspect TUI',
            'model' => 'test/model', 'reasoning' => 'medium', 'turn_no' => 1,
            'llm_step_count' => 1, 'elapsed_ms' => 1000,
        ];
        $progress2 = $progress1;
        $progress2['turn_no'] = 2;
        $progress2['llm_step_count'] = 2;
        $progress2['elapsed_ms'] = 2500;

        $this->accept('tool_execution.output_delta', [
            'tool_call_id' => 'tc_sub', 'tool_name' => 'subagent', 'subagent_progress' => $progress1,
        ]);
        $this->accept('tool_execution.output_delta', [
            'tool_call_id' => 'tc_sub', 'tool_name' => 'subagent', 'subagent_progress' => $progress2,
        ]);

        $blocks = $this->projector->blocks();
        $this->assertCount(1, $blocks);
        $block = $blocks[0];
        $this->assertSame('tool_result_tc_sub', $block->id);
        $this->assertStringContainsString('subagent scout', $block->text);
        $this->assertStringContainsString('running scout', $block->text);
        $this->assertStringContainsString('2 LLM steps', $block->text);
        $this->assertStringNotContainsString(' turns', $block->text);
        $this->assertStringContainsString('Task: Inspect TUI', $block->text);
        $this->assertStringContainsString('Artifacts:', $block->text);
        $this->assertStringContainsString('agent_abc', $block->text);
        $this->assertStringNotContainsString('subagent scout running | turn 1', $block->text);
        $progress = $block->meta['subagent_progress'] ?? null;
        $this->assertInstanceOf(SubagentProgressSnapshotDTO::class, $progress);
        $this->assertSame(2, $progress->llmStepCount);
    }

    public function testProgressFormatterTruncationKeepsValidUtf8(): void
    {
        $box = "\u{2500}";
        $this->assertTrue(mb_check_encoding($box, 'UTF-8'));
        $this->accept('tool_execution.started', [
            'tool_call_id' => 'tc_utf8', 'tool_name' => 'subagent',
        ]);
        $this->accept('tool_execution.output_delta', [
            'tool_call_id' => 'tc_utf8',
            'tool_name' => 'subagent',
            'subagent_progress' => [
                'status' => 'running', 'agent_name' => 'scout',
                'artifact_id' => 'agent_utf8', 'agent_run_id' => 'child-utf8',
                'task_summary' => str_repeat($box, 160),
                'model' => 'test/model', 'reasoning' => 'medium', 'turn_no' => 1,
                'llm_step_count' => 1, 'elapsed_ms' => 1000,
                'assistant_excerpt' => str_repeat($box, 260),
            ],
        ]);

        $block = $this->projector->blocks()[0];
        $this->assertTrue(mb_check_encoding($block->text, 'UTF-8'));
        $this->assertStringContainsString('…', $block->text);
        $this->assertStringContainsString('Task: '.$box, $block->text);
    }

    public function testProgressTextNamesTheChildByAgentId(): void
    {
        $this->accept('tool_execution.started', ['tool_call_id' => 'tc_handle', 'tool_name' => 'subagent']);
        $this->accept('tool_execution.output_delta', [
            'tool_call_id' => 'tc_handle',
            'tool_name' => 'subagent',
            'subagent_progress' => [
                'status' => 'running', 'agent_name' => 'scout', 'agent_id' => 'otter-4821',
                'artifact_id' => 'agent_handle', 'agent_run_id' => 'child-handle',
                'task_summary' => 'inspect', 'model' => 'test/model', 'reasoning' => 'medium',
                'artifact_path' => 'artifacts/agents/agent_handle/',
            ],
        ]);

        $text = $this->projector->blocks()[0]->text;
        $this->assertStringContainsString("agent_id: otter-4821\nArtifacts: artifacts/agents/agent_handle/", $text);
        $this->assertStringNotContainsString('child-handle', $text);
    }

    public function testRichSubagentProgressCoalescesWithoutDeltaSpam(): void
    {
        $this->accept('tool_execution.started', [
            'tool_call_id' => 'tc_rich', 'tool_name' => 'subagent',
        ]);

        $progress1 = [
            'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_rich', 'agent_run_id' => 'run-rich', 'task_summary' => 'Inspect docs',
            'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'high', 'turn_no' => 2, 'elapsed_ms' => 139000,
            'tool_count' => 5, 'total_tokens' => 49000, 'input_tokens' => 35000, 'output_tokens' => 14000,
            'reasoning_tokens' => 584000, 'cost' => 0.0104,
            'artifact_path' => 'artifacts/agents/agent_rich',
            'recent_tools' => ['read: path="docs/agents.md"'],
            'assistant_excerpt' => 'Scanning agent docs.',
        ];
        $progress2 = $progress1;
        $progress2['turn_no'] = 3;
        $progress2['tool_count'] = 38;
        $progress2['recent_tools'] = ['bash: command="grep -n subagent"'];

        $this->accept('tool_execution.output_delta', [
            'tool_call_id' => 'tc_rich', 'tool_name' => 'subagent', 'subagent_progress' => $progress1,
        ]);
        $this->accept('tool_execution.output_delta', [
            'tool_call_id' => 'tc_rich', 'tool_name' => 'subagent', 'subagent_progress' => $progress2,
        ]);

        $blocks = $this->projector->blocks();
        $this->assertCount(1, $blocks);
        $text = $blocks[0]->text;
        $this->assertStringContainsString('38 tools', $text);
        $this->assertStringContainsString('49k tok', $text);
        $this->assertStringContainsString('deepseek/deepseek-v4-flash (reasoning: high)', $text);
        $this->assertStringContainsString('grep', $text);
        $this->assertStringNotContainsString('docs/agents.md', $text);
        $this->assertStringNotContainsString('| turn 2 | artifact', $text);
    }

    public function testSubagentProgressTerminalAfterCompleted(): void
    {
        $this->accept('tool_execution.started', [
            'tool_call_id' => 'tc_done', 'tool_name' => 'subagent',
        ]);

        $running = [
            'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_done', 'agent_run_id' => 'run-done', 'task_summary' => 'Inspect TUI',
            'model' => 'test/model', 'reasoning' => 'medium', 'turn_no' => 2, 'elapsed_ms' => 5000,
        ];
        $completed = $running;
        $completed['status'] = 'completed';
        $completed['turn_no'] = 3;
        $completed['tool_count'] = 5;
        $completed['total_tokens'] = 9000;
        $completed['artifact_path'] = 'artifacts/agents/agent_done';

        $this->accept('tool_execution.output_delta', [
            'tool_call_id' => 'tc_done', 'tool_name' => 'subagent', 'subagent_progress' => $running,
        ]);
        $this->accept('tool_execution.output_delta', [
            'tool_call_id' => 'tc_done', 'tool_name' => 'subagent', 'subagent_progress' => $completed,
        ]);

        $handoff = "Subagent scout completed.\nArtifact: agent_done\n\nDone.";
        $this->accept('tool_execution.completed', [
            'tool_call_id' => 'tc_done', 'result' => $handoff,
        ]);

        $block = $this->projector->blocks()[0];
        $this->assertStringContainsString('completed scout | 5 tools | 9k tok | 5s', $block->text);
        $this->assertStringNotContainsString('running scout', $block->text);
        $this->assertStringContainsString('agent_done', $block->text);
        $this->assertStringContainsString('Done.', $block->text);
        $this->assertTrue($block->meta['subagent_final'] ?? false);
    }

    public function testSubagentProgressFailedPreservesStructuredWidget(): void
    {
        $this->accept('tool_execution.started', [
            'tool_call_id' => 'tc_fail', 'tool_name' => 'subagent',
        ]);

        $failed = [
            'status' => 'failed', 'agent_name' => 'scout',
            'artifact_id' => 'agent_fail', 'agent_run_id' => 'run-fail', 'task_summary' => 'Inspect TUI',
            'model' => 'test/model', 'reasoning' => 'medium', 'turn_no' => 2, 'elapsed_ms' => 5000,
            'artifact_path' => 'artifacts/agents/agent_fail',
        ];

        $this->accept('tool_execution.output_delta', [
            'tool_call_id' => 'tc_fail', 'tool_name' => 'subagent', 'subagent_progress' => $failed,
        ]);
        $this->accept('tool_execution.failed', [
            'tool_call_id' => 'tc_fail', 'result' => 'Subagent tool failed: child denied approval.',
        ]);

        $block = $this->projector->blocks()[0];
        $this->assertStringContainsString('failed scout', $block->text);
        $this->assertStringContainsString('agent_fail', $block->text);
        $this->assertStringContainsString('child denied approval', $block->text);
        $this->assertTrue($block->meta['subagent_final'] ?? false);
        $this->assertSame('subagent', $block->meta['tool_name'] ?? null);
    }

    public function testPresentMalformedSubagentProgressPropagates(): void
    {
        $this->accept('tool_execution.started', [
            'tool_call_id' => 'tc_bad', 'tool_name' => 'subagent',
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('subagent_progress payload must be an array when present.');
        $this->accept('tool_execution.output_delta', [
            'tool_call_id' => 'tc_bad', 'tool_name' => 'subagent', 'subagent_progress' => 'not-an-array',
        ]);
    }

    public function testPresentIncompleteSubagentProgressPropagatesOnDenormalize(): void
    {
        $this->accept('tool_execution.started', [
            'tool_call_id' => 'tc_incomplete', 'tool_name' => 'subagent',
        ]);

        $this->expectException(\Throwable::class);
        $this->accept('tool_execution.output_delta', [
            'tool_call_id' => 'tc_incomplete',
            'tool_name' => 'subagent',
            'subagent_progress' => [
                'status' => 'running',
                // missing required identity fields
            ],
        ]);
    }

    public function testPresentValidProgressStoresTypedMeta(): void
    {
        $this->accept('tool_execution.started', [
            'tool_call_id' => 'tc_typed', 'tool_name' => 'subagent',
        ]);

        $this->accept('tool_execution.output_delta', [
            'tool_call_id' => 'tc_typed',
            'tool_name' => 'subagent',
            'subagent_progress' => SubagentProgressSerializerTestSupport::canonicalSingleWire(
                agentName: 'scout',
                artifactId: 'agent_typed',
                agentRunId: 'run-typed',
                taskSummary: 'Inspect typed meta',
            ),
        ]);

        $block = $this->projector->blocks()[0];
        $progress = $block->meta['subagent_progress'] ?? null;
        $this->assertInstanceOf(SubagentProgressSnapshotDTO::class, $progress);
        $this->assertSame('scout', $progress->agentName);
        $this->assertSame('test/model', $progress->model);
        $this->assertStringContainsString('subagent scout', $block->text);
    }

    /** 0.4.3 stored progress events and no snapshot in the result. The events were written by that release. */
    public function testCardsOfAnOlderReleaseKeepTheirStoredProgress(): void
    {
        $serializer = AttributeSerializerValidatorTestFactory::serializer();
        $mapper = new RuntimeEventMapper(new EventDispatcher(), new ToolExecutionEndPayloadCodec($serializer), $serializer);
        foreach (file(\dirname(__DIR__, 2).'/Fixtures/upgrade-0.4.3/subagent-cards.jsonl', \FILE_IGNORE_NEW_LINES) as $line) {
            $event = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            $this->projector->accept($mapper->toRuntimeEvent(new RunEvent($event['run_id'], $event['seq'], $event['turn_no'], $event['type'], $event['payload'])));
        }

        $cards = array_values(array_filter($this->projector->blocks(), static fn (TranscriptBlock $block): bool => TranscriptBlockKindEnum::ToolResult === $block->kind));
        $this->assertSame(['completed', 'failed'], array_map(static fn (TranscriptBlock $card): string => $card->meta['subagent_progress']->status, $cards));
        $this->assertSame([4299, 2279], array_map(static fn (TranscriptBlock $card): int => $card->meta['subagent_progress']->totalTokens, $cards));
        $this->assertSame([true, true], array_map(static fn (TranscriptBlock $card): bool => $card->meta['subagent_final'], $cards));
        $this->assertStringContainsString('timed out after 60 seconds', $cards[1]->text);
    }

    /** @param array<string, mixed> $payload */
    private function accept(string $type, array $payload): void
    {
        $this->projector->accept(new RuntimeEvent(
            type: $type,
            runId: 'run_subagent',
            seq: $this->seq++,
            payload: $payload,
        ));
    }
}
