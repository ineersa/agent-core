<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Runtime;

use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundChildStatusDTO;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Tests\Support\SubagentProgressSerializerTestSupport;
use Ineersa\Tui\Runtime\SubagentLiveCatalog;
use Ineersa\Tui\Runtime\SubagentLiveChildDTO;
use Ineersa\Tui\Runtime\SubagentLiveStatusEnum;
use Ineersa\Tui\Tests\Support\ChildContextStatisticsFixture;
use PHPUnit\Framework\TestCase;

/** @covers \Ineersa\Tui\Runtime\SubagentLiveCatalog */
final class SubagentLiveCatalogTest extends TestCase
{
    public function testAllActiveStatusesPrecedeFinishedChildrenAndReorderOnCompletion(): void
    {
        $catalog = new SubagentLiveCatalog();
        $rows = [];
        foreach (['completed', 'failed', 'cancelled', 'done', 'unknown', 'pending', 'running', 'waiting_human', 'cancelling'] as $status) {
            $rows[] = new BackgroundChildStatusDTO($status, $status, 'fork', 'task', 'provider/model', 'low', $status, true);
        }
        $catalog->synchronizeOperationalStatus($rows);
        $children = $catalog->all();
        $this->assertSame('waiting_human', $children[0]->artifactId);
        $this->assertSame([true, true, true, true, false, false, false, false, false], array_map(static fn ($child): bool => $child->isRunning(), $children));

        $catalog->synchronizeOperationalStatus([
            new BackgroundChildStatusDTO('running', 'running', 'fork', 'task', 'provider/model', 'low', 'completed', true),
            new BackgroundChildStatusDTO('completed', 'completed', 'scout', 'resumed task', 'provider/model', 'low', 'running', true),
        ]);
        $children = $catalog->all();
        $this->assertSame([true, true, true, true, false, false, false, false, false], array_map(static fn ($child): bool => $child->isRunning(), $children));
        $this->assertContains('completed', array_column(\array_slice($children, 0, 4), 'artifactId'));
        $this->assertContains('running', array_column(\array_slice($children, 4), 'artifactId'));
    }

    public function testActiveIdentityIndexSettlesReactivatesAndRemovesChildren(): void
    {
        $catalog = new SubagentLiveCatalog();
        foreach (['running', 'waiting_human', 'completed', 'running', 'cancelled', 'failed'] as $status) {
            $catalog->synchronizeOperationalStatus([new BackgroundChildStatusDTO('run', 'artifact', 'fork', 'task', 'provider/model', 'low', $status, true)]);
            $terminal = \in_array($status, ['completed', 'cancelled', 'failed'], true);
            $this->assertSame($terminal ? [] : ['run'], $catalog->activeRunIds());
        }
        $catalog->dismissArtifactId('artifact');
        $this->assertSame([], $catalog->activeRunIds());
        $this->assertSame([], (new SubagentLiveCatalog())->activeRunIds(), 'Session reset constructs a fresh catalog.');
    }

    public function testOperationalRefreshUpdatesMetadataWithoutParentProgressAndIdenticalSnapshotsAreNoOps(): void
    {
        $catalog = new SubagentLiveCatalog();
        $child = new BackgroundChildStatusDTO('run', 'artifact', 'fork', 'task', 'provider/model', 'low', 'running', true);
        $catalog->synchronizeOperationalStatus([$child]);
        $first = $catalog->findByArtifactId('artifact');
        $this->assertNotNull($first);
        $this->assertSame('provider/model', $first->model);
        $catalog->synchronizeOperationalStatus([$child]);
        $this->assertSame($first, $catalog->findByArtifactId('artifact'));
        $catalog->synchronizeOperationalStatus([new BackgroundChildStatusDTO('run', 'artifact', 'fork', 'task', 'provider/new-model', 'high', 'running', true, 23000, 272000)]);
        $current = $catalog->findByArtifactId('artifact');
        $this->assertNotNull($current);
        $this->assertSame('provider/new-model', $current->model);
        $this->assertSame('high', $current->reasoning);
        $this->assertSame(23000, $current->latestInputTokens);
        $this->assertSame(272000, $current->contextWindow);
        $catalog->synchronizeOperationalStatus([new BackgroundChildStatusDTO('run', 'artifact', 'fork', 'task', 'provider/new-model', 'high', 'waiting_human', true, 23000, 272000)]);
        $this->assertTrue($catalog->findByArtifactId('artifact')->needsAttention());
        $catalog->synchronizeOperationalStatus([new BackgroundChildStatusDTO('run', 'artifact', 'fork', 'task', 'provider/new-model', 'high', 'completed', true, 23000, 272000)]);
        $this->assertFalse($catalog->findByArtifactId('artifact')->needsAttention());
        $this->assertTrue($catalog->findByArtifactId('artifact')->isTerminal());
    }

    public function testAgentIdSurvivesRowsThatDoNotCarryIt(): void
    {
        $catalog = new SubagentLiveCatalog();
        $catalog->synchronizeOperationalStatus([new BackgroundChildStatusDTO('run', 'artifact', 'fork', 'task', 'provider/model', 'low', 'running', true)]);
        $this->assertNull($catalog->findByArtifactId('artifact')?->agentId);
        $catalog->synchronizeOperationalStatus([new BackgroundChildStatusDTO('run', 'artifact', 'fork', 'task', 'provider/model', 'low', 'running', true, agentId: 'otter-4821')]);
        $this->assertSame('otter-4821', $catalog->findByArtifactId('artifact')?->agentId, 'A newly known agent_id refreshes an otherwise identical row.');
        $catalog->synchronizeOperationalStatus([new BackgroundChildStatusDTO('run', 'artifact', 'fork', 'task', 'provider/model', 'low', 'waiting_human', true)]);
        $this->assertSame('otter-4821', $catalog->findByArtifactId('artifact')?->agentId);
        $catalog->applyChildStatus('artifact', SubagentLiveStatusEnum::Running);
        $this->assertSame('otter-4821', $catalog->findByArtifactId('artifact')?->agentId);
    }

    public function testIngestsSingleModeProgressWithAgentRunId(): void
    {
        $catalog = new SubagentLiveCatalog();
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', [
            'mode' => 'single',
            'status' => 'running',
            'agent_name' => 'scout',
            'artifact_id' => 'agent_a',
            'agent_run_id' => 'child-run-1',
            'task_summary' => 'Find files',
            'model' => 'deepseek/deepseek-v4-flash',
            'reasoning' => 'medium',
        ]));

        $all = $catalog->all();
        $this->assertCount(1, $all);
        $this->assertSame('child-run-1', $all[0]->agentRunId);
        $this->assertSame(SubagentLiveStatusEnum::Running, $all[0]->status);
    }

    public function testPreservesAgentRunIdWhenLaterProgressOmitsIt(): void
    {
        $catalog = new SubagentLiveCatalog();
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', [
            'mode' => 'single', 'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_a', 'agent_run_id' => 'child-run-1', 'task_summary' => 'Task',
            'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'medium',
        ]));
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', [
            'mode' => 'single', 'status' => 'completed', 'agent_name' => 'scout',
            'artifact_id' => 'agent_a', 'agent_run_id' => 'child-run-1', 'task_summary' => 'Task done',
            'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'medium',
        ]));

        $child = $catalog->findByArtifactId('agent_a');
        $this->assertNotNull($child);
        $this->assertSame('child-run-1', $child->agentRunId);
        $this->assertSame(SubagentLiveStatusEnum::Completed, $child->status);
    }

    public function testMalformedMissingAgentRunIdFailsVisibly(): void
    {
        $catalog = new SubagentLiveCatalog();
        $this->expectException(\Throwable::class);
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', [
            'mode' => 'single', 'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_a', 'task_summary' => 'No id',
            'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'medium',
        ]));
    }

    public function testIngestsIndependentChildSnapshots(): void
    {
        $catalog = new SubagentLiveCatalog();
        foreach ([
            ['agent_name' => 'scout', 'artifact_id' => 'a1', 'agent_run_id' => 'run-1', 'status' => 'running', 'task_summary' => 'One', 'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'medium'],
            ['agent_name' => 'worker', 'artifact_id' => 'a2', 'agent_run_id' => 'run-2', 'status' => 'completed', 'task_summary' => 'Two', 'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'high'],
        ] as $progress) {
            SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', $progress));
        }
        $this->assertCount(2, $catalog->all());
        $this->assertSame(SubagentLiveStatusEnum::Completed, $catalog->findByArtifactId('a2')?->status);
    }

    public function testResumeProgressWithChangedTaskReopensCompletedCatalogEntry(): void
    {
        $catalog = new SubagentLiveCatalog();
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', [
            'mode' => 'single', 'status' => 'completed', 'agent_name' => 'scout',
            'artifact_id' => 'agent_a', 'agent_run_id' => 'child-run-1', 'task_summary' => 'Task A',
            'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'medium',
        ]));
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', [
            'mode' => 'single', 'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_a', 'agent_run_id' => 'child-run-1', 'task_summary' => 'Task B',
            'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'medium',
        ]));

        $child = $catalog->findByArtifactId('agent_a');
        $this->assertNotNull($child);
        $this->assertSame(SubagentLiveStatusEnum::Running, $child->status);
        $this->assertSame('Task B', $child->taskSummary);
    }

    public function testStaleRunningProgressWithSameTaskDoesNotReopenCompletedCatalogEntry(): void
    {
        $catalog = new SubagentLiveCatalog();
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', [
            'mode' => 'single', 'status' => 'completed', 'agent_name' => 'scout',
            'artifact_id' => 'agent_a', 'agent_run_id' => 'child-run-1', 'task_summary' => 'Task A',
            'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'medium',
        ]));
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', [
            'mode' => 'single', 'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_a', 'agent_run_id' => 'child-run-1', 'task_summary' => 'Task A',
            'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'medium',
        ]));

        $child = $catalog->findByArtifactId('agent_a');
        $this->assertNotNull($child);
        $this->assertSame(SubagentLiveStatusEnum::Completed, $child->status);
    }

    public function testWaitingHumanChildrenSortBeforeRunning(): void
    {
        $catalog = new SubagentLiveCatalog();
        foreach ([
            ['agent_name' => 'scout', 'artifact_id' => 'a1', 'agent_run_id' => 'run-1', 'status' => 'running', 'task_summary' => 'One', 'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'medium'],
            ['agent_name' => 'worker', 'artifact_id' => 'a2', 'agent_run_id' => 'run-2', 'status' => 'waiting_human', 'task_summary' => 'Two', 'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'high'],
        ] as $progress) {
            SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', $progress));
        }

        $all = $catalog->all();
        $this->assertSame('a2', $all[0]->artifactId);
        $this->assertTrue($all[0]->needsAttention());
    }

    public function testDismissedArtifactStaysHiddenAfterStaleProgress(): void
    {
        $catalog = new SubagentLiveCatalog();
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', [
            'mode' => 'single', 'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_a', 'agent_run_id' => 'child-run-1', 'task_summary' => 'Task',
            'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'medium',
        ]));
        $removed = $catalog->dismissArtifactId('agent_a');
        $this->assertNotNull($removed);
        $this->assertTrue($catalog->isDismissed('agent_a'));
        $this->assertNull($catalog->findByArtifactId('agent_a'));

        SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', [
            'mode' => 'single', 'status' => 'running', 'agent_name' => 'scout',
            'artifact_id' => 'agent_a', 'agent_run_id' => 'child-run-1', 'task_summary' => 'Stale',
            'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'medium',
        ]));
        $this->assertNull($catalog->findByArtifactId('agent_a'));
    }

    public function testCatalogChildExposesModelAndLatestInputTokensFromProgress(): void
    {
        $catalog = new SubagentLiveCatalog();
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', [
            'mode' => 'single',
            'status' => 'completed',
            'agent_name' => 'scout',
            'artifact_id' => 'agent_ctx',
            'agent_run_id' => 'child-run-ctx',
            'task_summary' => 'Context stats',
            'model' => ChildContextStatisticsFixture::MODEL,
            'reasoning' => 'high',
            'latest_input_tokens' => ChildContextStatisticsFixture::LATEST_INPUT_TOKENS,
            'context_window' => ChildContextStatisticsFixture::CONTEXT_WINDOW,
        ]));

        $child = $catalog->findByArtifactId('agent_ctx');
        $this->assertNotNull($child);
        $this->assertSame(ChildContextStatisticsFixture::MODEL, $this->childContextString($child, 'model'));
        $this->assertSame('high', $this->childContextString($child, 'reasoning'));
        $this->assertSame(ChildContextStatisticsFixture::LATEST_INPUT_TOKENS, $this->childContextInt($child, 'latestInputTokens'));
        $this->assertSame(ChildContextStatisticsFixture::CONTEXT_WINDOW, $this->childContextInt($child, 'contextWindow'));
    }

    public function testCatalogPreservesModelAndLatestInputTokensAcrossStatusUpdates(): void
    {
        $catalog = new SubagentLiveCatalog();
        $base = [
            'mode' => 'single',
            'agent_name' => 'scout',
            'artifact_id' => 'agent_ctx',
            'agent_run_id' => 'child-run-ctx',
            'task_summary' => 'Context stats',
            'model' => ChildContextStatisticsFixture::MODEL,
            'reasoning' => 'high',
            'latest_input_tokens' => ChildContextStatisticsFixture::LATEST_INPUT_TOKENS,
            'context_window' => ChildContextStatisticsFixture::CONTEXT_WINDOW,
        ];
        SubagentProgressSerializerTestSupport::ingestCatalogEvent($catalog, $this->progressEvent('parent-1', $base + ['status' => 'running']));
        $catalog->applyChildStatus('agent_ctx', SubagentLiveStatusEnum::Cancelled);

        $child = $catalog->findByArtifactId('agent_ctx');
        $this->assertNotNull($child);
        $this->assertSame(SubagentLiveStatusEnum::Cancelled, $child->status);
        $this->assertSame(ChildContextStatisticsFixture::MODEL, $this->childContextString($child, 'model'));
        $this->assertSame('high', $this->childContextString($child, 'reasoning'));
        $this->assertSame(ChildContextStatisticsFixture::LATEST_INPUT_TOKENS, $this->childContextInt($child, 'latestInputTokens'));
        $this->assertSame(ChildContextStatisticsFixture::CONTEXT_WINDOW, $this->childContextInt($child, 'contextWindow'));
    }

    /** @param array<string, mixed> $progress */
    private function progressEvent(string $runId, array $progress): RuntimeEvent
    {
        return new RuntimeEvent(
            type: RuntimeEventTypeEnum::ToolExecutionOutputDelta->value,
            runId: $runId,
            seq: 1,
            payload: ['tool_call_id' => 'tc1', 'tool_name' => 'subagent', 'delta' => '', 'subagent_progress' => $progress],
        );
    }

    private function childContextString(SubagentLiveChildDTO $child, string $property): ?string
    {
        if (!property_exists($child, $property)) {
            $this->fail('SubagentLiveChildDTO must expose '.$property.' for child context statistics');
        }

        $value = $child->$property;

        return \is_string($value) ? $value : null;
    }

    private function childContextInt(SubagentLiveChildDTO $child, string $property): int
    {
        if (!property_exists($child, $property)) {
            $this->fail('SubagentLiveChildDTO must expose '.$property.' for child context statistics');
        }

        return (int) $child->$property;
    }
}
