<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\Batch\Deferred\Progress;

use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressSnapshotFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentBatchProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildLaunchStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Projection\DeferredSubagentChildProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Runtime\DTO\SubagentProgressSnapshotDTO;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\MockClock;

/**
 * Thesis: child elapsed_ms freezes from startedAt/terminalCompletedAt; single
 * terminal snapshots do not keep advancing from batch start on later rebuilds.
 */
final class DeferredSubagentBatchProgressSnapshotFactoryTest extends IsolatedKernelTestCase
{
    public function testSnapshotsCarryTheReservedAgentIdFromOneRegistrySnapshot(): void
    {
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('progress agent_id');
        $registry = self::getContainer()->get(AgentArtifactRegistry::class);
        $registry->create($parent, 'agent_other', 'child-other', 'scout');
        $registry->create($parent, 'agent_1', 'child-1', 'scout');
        $factory = $this->factory(new MockClock(new \DateTimeImmutable('2026-01-01T00:05:00Z')));
        $started = new \DateTimeImmutable('2026-01-01T00:00:00Z');
        $batch = $this->singleBatch(
            child: $this->child(1, 'child-1', 'agent_1', $started, null, $this->projection(RunStatus::Running, toolCount: 1, totalTokens: 10)),
            startedAt: $started,
            parentRunId: $parent,
        );

        $agentId = $registry->agentIdOf($parent, 'agent_1');
        $this->assertNotNull($agentId);
        $this->assertSame($agentId, $factory->buildNormalPayload($batch)->agentId);
        $this->assertSame($agentId, $factory->buildSingleForcedPayload($batch, DeferredSubagentInterruptionKindEnum::Timeout)->agentId);
        // Internal identity stays on the snapshot for runtime control.
        $this->assertSame('agent_1', $factory->buildNormalPayload($batch)->artifactId);
        $this->assertSame('child-1', $factory->buildNormalPayload($batch)->agentRunId);
    }

    public function testInterruptionBeforeReservationHasNoAgentId(): void
    {
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('progress unreserved');
        $started = new \DateTimeImmutable('2026-01-01T00:00:00Z');
        $batch = $this->singleBatch(
            child: $this->child(1, 'child-1', 'agent_1', $started, null, null),
            startedAt: $started,
            parentRunId: $parent,
        );

        $this->assertNull($this->factory(new MockClock())->buildSingleForcedPayload($batch, DeferredSubagentInterruptionKindEnum::ParentCancelled)->agentId);
    }

    public function testUnreadableRegistryDropsOnlyTheCardHandleAndLogsWhy(): void
    {
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('progress corrupt registry');
        $registry = self::getContainer()->get(AgentArtifactRegistry::class);
        $registry->create($parent, 'agent_1', 'child-1', 'scout');
        $path = self::getContainer()->get(SessionAgentArtifactPathResolver::class)->registryPath($parent);
        $this->assertStringStartsWith(realpath(getcwd()).\DIRECTORY_SEPARATOR, realpath($path));
        $this->assertFalse(is_link($path));
        file_put_contents($path, 'corrupt');
        $started = new \DateTimeImmutable('2026-01-01T00:00:00Z');
        $batch = $this->singleBatch(
            child: $this->child(1, 'child-1', 'agent_1', $started, null, null),
            startedAt: $started,
            parentRunId: $parent,
        );
        $logger = new TestLogger();

        $snapshot = $this->factory(new MockClock(), $logger)->buildNormalPayload($batch);

        $this->assertNull($snapshot->agentId);
        $this->assertSame('agent_1', $snapshot->artifactId);
        $warnings = array_values(array_filter($logger->records, static fn (array $record): bool => 'warning' === $record['level'] && 'deferred_subagent_batch.progress_agent_id_unavailable' === $record['message']));
        $this->assertNotSame([], $warnings);
        $this->assertStringContainsString('Corrupt registry.json', $warnings[0]['context']['error']);
    }

    /**
     * Every field of normal, timeout and cancelled snapshots, with and without a lifecycle
     * projection: cache ratios are clamped, and zero cost, unknown windows and empty text are null.
     */
    #[DataProvider('snapshotCases')]
    public function testSnapshotFieldsForNormalTimeoutAndCancelledPayloads(?DeferredChildRunLifecycleProjectionDTO $projection, ?DeferredSubagentInterruptionKindEnum $interruption, SubagentProgressSnapshotDTO $expected): void
    {
        $started = new \DateTimeImmutable('2026-01-01T00:00:00Z');
        $batch = $this->singleBatch(child: $this->child(1, 'child-1', 'agent_1', $started, null, $projection), startedAt: $started);
        $factory = $this->factory(new MockClock(new \DateTimeImmutable('2026-01-01T00:00:42Z')));

        $snapshot = null === $interruption ? $factory->buildNormalPayload($batch) : $factory->buildSingleForcedPayload($batch, $interruption);

        $this->assertEquals($expected, $snapshot);
    }

    public static function snapshotCases(): iterable
    {
        $full = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Running,
            childTurnNo: 3,
            lastCommittedSeq: 9,
            model: 'deepseek/deepseek-v4-flash',
            reasoning: 'high',
            assistantExcerpt: 'Found the rendering path',
            toolCount: 2,
            llmStepCount: 4,
            inputTokens: 35000,
            latestInputTokens: 25000,
            contextWindow: 128000,
            outputTokens: 14000,
            reasoningTokens: 5000,
            totalTokens: 54000,
            cost: 0.0104,
            recentTools: ['read: path="a.php"'],
            activeToolLine: 'bash: command="ls"',
            cacheReadTokens: 30,
            cacheInputTokens: 120,
        );
        $sparse = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::WaitingHuman,
            childTurnNo: 1,
            lastCommittedSeq: 2,
            model: 'test/model',
            reasoning: 'low',
            assistantExcerpt: '',
            cost: 0.0,
            activeToolLine: '',
            cacheReadTokens: 5,
            cacheInputTokens: 0,
        );
        $overfull = new DeferredChildRunLifecycleProjectionDTO(
            childStatus: RunStatus::Completed,
            childTurnNo: 2,
            lastCommittedSeq: 5,
            model: 'test/model',
            reasoning: 'medium',
            cacheReadTokens: 150,
            cacheInputTokens: 100,
        );
        $expected = static fn (string $status, string $model, string $reasoning, int $turnNo, array $fields = []): SubagentProgressSnapshotDTO => new SubagentProgressSnapshotDTO(...[
            'status' => $status,
            'agentName' => 'scout',
            'artifactId' => 'agent_1',
            'agentRunId' => 'child-1',
            'taskSummary' => 'task scout',
            'model' => $model,
            'reasoning' => $reasoning,
            'elapsedMs' => 42000,
            'turnNo' => $turnNo,
            'artifactPath' => 'artifacts/agents/agent_1',
            ...$fields,
        ]);
        $fullFields = [
            'toolCount' => 2,
            'llmStepCount' => 4,
            'inputTokens' => 35000,
            'latestInputTokens' => 25000,
            'outputTokens' => 14000,
            'reasoningTokens' => 5000,
            'totalTokens' => 54000,
            'recentTools' => ['read: path="a.php"'],
            'cost' => 0.0104,
            'contextWindow' => 128000,
            'assistantExcerpt' => 'Found the rendering path',
            'activeTool' => 'bash: command="ls"',
            'cacheReadHitPercentage' => 25.0,
        ];

        yield 'normal with lifecycle' => [$full, null, $expected('running', 'deepseek/deepseek-v4-flash', 'high', 3, $fullFields)];
        yield 'normal with empty values' => [$sparse, null, $expected('waiting_human', 'test/model', 'low', 1)];
        yield 'normal clamps cache ratio' => [$overfull, null, $expected('completed', 'test/model', 'medium', 2, ['cacheReadHitPercentage' => 100.0])];
        yield 'normal before lifecycle' => [null, null, $expected('running', 'test/model', 'medium', 0)];
        yield 'timeout with lifecycle' => [$full, DeferredSubagentInterruptionKindEnum::Timeout, $expected('failed', 'deepseek/deepseek-v4-flash', 'high', 3, $fullFields)];
        yield 'timeout before lifecycle' => [null, DeferredSubagentInterruptionKindEnum::Timeout, $expected('failed', 'test/model', 'medium', 0)];
        yield 'cancelled with lifecycle' => [$full, DeferredSubagentInterruptionKindEnum::ParentCancelled, $expected('cancelled', 'deepseek/deepseek-v4-flash', 'high', 3, $fullFields)];
        yield 'cancelled before lifecycle' => [null, DeferredSubagentInterruptionKindEnum::ParentCancelled, $expected('cancelled', 'test/model', 'medium', 0)];
    }

    #[DataProvider('terminalStatuses')]
    public function testSingleTerminalElapsedFreezesFromChildTimestamps(RunStatus $status): void
    {
        $clock = new MockClock(new \DateTimeImmutable('2026-01-01T00:05:00Z'));
        $factory = $this->factory($clock);
        $started = new \DateTimeImmutable('2026-01-01T00:00:00Z');
        $terminal = new \DateTimeImmutable('2026-01-01T00:02:19Z');
        $batch = $this->singleBatch(
            child: $this->child(
                index: 1,
                runId: 'child-1',
                artifactId: 'agent_1',
                startedAt: $started,
                terminalCompletedAt: $terminal,
                projection: $this->projection($status, toolCount: 38, totalTokens: 49000),
            ),
            startedAt: $started,
        );

        $first = $factory->buildNormalPayload($batch);
        $this->assertInstanceOf(SubagentProgressSnapshotDTO::class, $first);
        $this->assertSame(139000, $first->elapsedMs);

        $clock->modify('+10 minutes');
        $second = $factory->buildNormalPayload($batch);
        $this->assertInstanceOf(SubagentProgressSnapshotDTO::class, $second);
        $this->assertSame(139000, $second->elapsedMs);
    }

    public static function terminalStatuses(): iterable
    {
        yield [RunStatus::Completed];
        yield [RunStatus::Failed];
        yield [RunStatus::Cancelled];
    }

    private function factory(MockClock $clock, ?TestLogger $logger = null): DeferredSubagentBatchProgressSnapshotFactory
    {
        return new DeferredSubagentBatchProgressSnapshotFactory(
            self::getContainer()->get(AgentArtifactRegistry::class),
            $logger ?? new TestLogger(),
            $clock,
        );
    }

    private function singleBatch(
        DeferredSubagentChildProjectionDTO $child,
        \DateTimeImmutable $startedAt,
        ?string $parentRunId = null,
    ): DeferredSubagentBatchProjectionDTO {
        return new DeferredSubagentBatchProjectionDTO(
            lifecycleId: 'batch-single',
            parentRunId: $parentRunId ?? self::getContainer()->get(HatfieldSessionStore::class)->createSession('progress elapsed'),
            parentTurnNo: 1,
            parentToolCallId: 'tc-1',
            parentOrderIndex: 0,
            launchStatus: DeferredSubagentBatchLaunchStatusEnum::Launched,
            aggregateProgressRevision: 1,
            deliveredProgressRevision: 0,
            terminalCompletionEnqueuedAt: null,
            startedAt: $startedAt,
            deadlineAt: null,
            createdAt: $startedAt,
            projectionVersion: 1,
            children: [$child],
        );
    }

    private function child(
        int $index,
        string $runId,
        string $artifactId,
        ?\DateTimeImmutable $startedAt,
        ?\DateTimeImmutable $terminalCompletedAt,
        ?DeferredChildRunLifecycleProjectionDTO $projection,
        string $agentName = 'scout',
    ): DeferredSubagentChildProjectionDTO {
        return new DeferredSubagentChildProjectionDTO(
            batchLifecycleId: 'batch-1',
            batchIndex: $index,
            childRunId: $runId,
            artifactId: $artifactId,
            agentName: $agentName,
            task: 'task '.$agentName,
            launchModel: 'test/model',
            launchReasoning: 'medium',
            launchStatus: DeferredSubagentChildLaunchStatusEnum::Launched,
            childEventCursor: 1,
            childLifecycleProjection: $projection,
            startedAt: $startedAt,
            terminalCompletedAt: $terminalCompletedAt,
            terminalStatus: null !== $terminalCompletedAt ? RunStatus::Completed->value : null,
            projectionVersion: 1,
        );
    }

    private function projection(
        RunStatus $status,
        int $toolCount = 0,
        int $totalTokens = 0,
    ): DeferredChildRunLifecycleProjectionDTO {
        return new DeferredChildRunLifecycleProjectionDTO(
            childStatus: $status,
            childTurnNo: 1,
            lastCommittedSeq: 1,
            model: 'test/model',
            reasoning: 'medium',
            toolCount: $toolCount,
            totalTokens: $totalTokens,
        );
    }
}
