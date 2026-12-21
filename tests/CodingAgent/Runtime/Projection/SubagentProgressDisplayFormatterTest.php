<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Projection;

use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Projection\SubagentProgressDisplayFormatter;
use PHPUnit\Framework\TestCase;

/**
 * Thesis: the usage footer and compact token count, shared by the transcript text and the TUI card,
 * keep their wording; only the separator between footer parts differs.
 */
final class SubagentProgressDisplayFormatterTest extends TestCase
{
    public function testFooterJoinsUsagePartsWithTheCallersSeparator(): void
    {
        $snapshot = $this->snapshot(llmStepCount: 2, inputTokens: 1500, outputTokens: 400, reasoningTokens: 2_000_000, cost: 0.01);

        $this->assertSame('2 LLM steps in:1.5k out:400 R2M $0.0100 test/model (reasoning: medium)', SubagentProgressDisplayFormatter::footer($snapshot));
        $this->assertSame('2 LLM steps · in:1.5k out:400 R2M · $0.0100 · test/model (reasoning: medium)', SubagentProgressDisplayFormatter::footer($snapshot, ' · '));
        $this->assertStringContainsString(SubagentProgressDisplayFormatter::footer($snapshot), (new SubagentProgressDisplayFormatter())->format($snapshot));
    }

    public function testFooterIsEmptyWithoutUsage(): void
    {
        $this->assertSame('', SubagentProgressDisplayFormatter::footer($this->snapshot()));
    }

    public function testCompactTokensPrefersTheTotalAndFallsBackToTheSum(): void
    {
        $this->assertSame('54k tok', SubagentProgressDisplayFormatter::compactTokens($this->snapshot(inputTokens: 1, totalTokens: 54000)));
        $this->assertSame('1.2k tok', SubagentProgressDisplayFormatter::compactTokens($this->snapshot(inputTokens: 1000, outputTokens: 200)));
        $this->assertNull(SubagentProgressDisplayFormatter::compactTokens($this->snapshot()));
    }

    private function snapshot(int $llmStepCount = 0, int $inputTokens = 0, int $outputTokens = 0, int $reasoningTokens = 0, int $totalTokens = 0, ?float $cost = null): SubagentProgressSnapshotDTO
    {
        return new SubagentProgressSnapshotDTO(
            status: 'running',
            agentName: 'scout',
            artifactId: 'agent_1',
            agentRunId: 'child-1',
            taskSummary: 'Task',
            model: 'test/model',
            reasoning: 'medium',
            llmStepCount: $llmStepCount,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
            reasoningTokens: $reasoningTokens,
            totalTokens: $totalTokens,
            cost: $cost,
        );
    }
}
