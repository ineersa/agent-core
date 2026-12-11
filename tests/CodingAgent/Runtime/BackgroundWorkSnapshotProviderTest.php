<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime;

use Doctrine\DBAL\Connection;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionAgentArtifactPathResolver;
use Ineersa\CodingAgent\Tests\Support\SqlLoggingKernel;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;

final class BackgroundWorkSnapshotProviderTest extends IsolatedKernelTestCase
{
    public function testActiveReservationOwnershipDoesNotRequireOperationalStateOrRegistryReads(): void
    {
        $container = self::getContainer();
        $root = $container->get(HatfieldSessionStore::class)->createSession('reservation');
        $child = $this->reserveChild($root, 'tool');
        $container->get(DeferredSubagentBatchRepository::class)->markBackgrounded((new DeferredSubagentBatchIdentityFactory())->batchLifecycleId($root, 'tool'), new \DateTimeImmutable());
        $identity = (new DeferredSubagentBatchIdentityFactory())->childIdentity($root, 'tool', 1);
        $container->get(AgentArtifactRegistry::class)->create($root, $identity['artifactId'], $child, 'scout');
        $provider = $container->get(BackgroundWorkSnapshotProvider::class);
        $container->get(RunOperationalProjectionRepository::class)->replace(new RunState($child, RunStatus::Running, parentRunId: $root));
        $this->assertSame([], $provider->snapshot('foreign')->children);
        $snapshot = $provider->snapshot($root);
        $this->assertSame([], $snapshot->work, 'Agent work is represented only by the children collection.');
        $this->assertSame([$child], array_column($snapshot->children, 'runId'));
        $this->assertTrue($snapshot->children[0]->backgrounded);
        $this->assertSame('running', $snapshot->children[0]->status);
    }

    public function testSnapshotQueriesAreBoundedAndNeverReadHistoricalRegistries(): void
    {
        $container = self::getContainer();
        $root = $container->get(HatfieldSessionStore::class)->createSession('history');
        $registry = $container->get(AgentArtifactRegistry::class);
        $registry->create($root, 'history', 'historical-run', 'fork');
        $path = $container->get(SessionAgentArtifactPathResolver::class)->registryPath($root);
        $this->assertStringStartsWith(realpath(getcwd()).\DIRECTORY_SEPARATOR, realpath($path));
        $this->assertFalse(is_link($path));
        file_put_contents($path, 'invalid registry: live snapshots must never read this');
        $provider = $container->get(BackgroundWorkSnapshotProvider::class);
        $logger = $container->get('test.sql_logger');
        foreach ([0, 100] as $history) {
            for ($index = 0; $index < $history; ++$index) {
                $child = $this->reserveChild($root, 'history-'.$index);
                $container->get(Connection::class)->update('deferred_subagent_child', ['terminal_status' => 'completed'], ['child_run_id' => $child]);
            }
            $logger->records = [];
            $snapshot = $provider->snapshot($root);
            $queries = array_filter($logger->records, static fn (array $row): bool => str_starts_with(ltrim($row['context']['sql'] ?? ''), 'SELECT'));
            $this->assertCount(2, $queries);
            $this->assertCount(0, $snapshot->children, 'Periodic refresh never hydrates historical terminal children.');
            $this->assertSame([], array_filter($snapshot->work, static fn ($work): bool => !$work->terminal));
            $this->assertCount($history, $provider->snapshot($root, includeChildHistory: true)->children);
        }
    }

    public function testFinalReconciliationIsExactAndResumedChildrenAreRediscovered(): void
    {
        $container = self::getContainer();
        $root = $container->get(HatfieldSessionStore::class)->createSession('final');
        $foreign = $this->reserveChild('foreign', 'foreign-child');
        $child = $this->reserveChild($root, 'active');
        $provider = $container->get(BackgroundWorkSnapshotProvider::class);
        $this->assertSame([$child], array_column($provider->snapshot($root)->children, 'runId'));
        $db = $container->get(Connection::class);
        $db->update('deferred_subagent_child', ['terminal_status' => 'completed', 'terminal_completed_at' => '2026-11-02 00:00:00'], ['child_run_id' => $child]);
        $final = $provider->snapshot($root, observedChildRunIds: [$child, $foreign]);
        $this->assertSame([$child], array_column($final->children, 'runId'));
        $this->assertSame('completed', $final->children[0]->status);
        $this->assertSame([], $provider->snapshot($root)->children, 'After terminal catalog settlement no history is returned.');
        $this->assertCount(1, $provider->snapshot($root, includeChildHistory: true)->children);
        // Resume rebind clears the durable terminal checkpoint; discovery must
        // not depend on the catalog already knowing the resumed child is active.
        $this->reserveChild($root, 'resume');
        $factory = new DeferredSubagentBatchIdentityFactory();
        $container->get(DeferredSubagentChildRepository::class)->rebindExistingChildToResumeBatch(
            $factory->batchLifecycleId($root, 'resume'), 2, $child, 'resumed', 'fork', 'resume task', 'provider/model', 'low',
        );
        $this->assertContains($child, array_column($provider->snapshot($root)->children, 'runId'));
    }

    public function testActiveQueriesUseIndexedSearchesWithRetainedHistory(): void
    {
        $container = self::getContainer();
        $root = $container->get(HatfieldSessionStore::class)->createSession('plans');
        $db = $container->get(Connection::class);
        for ($i = 0; $i < 1000; ++$i) {
            $child = $this->reserveChild($root, 'history-plan-'.$i);
            $db->update('deferred_subagent_child', ['terminal_status' => 'completed'], ['child_run_id' => $child]);
        }
        $provider = $container->get(BackgroundWorkSnapshotProvider::class);
        $logger = $container->get('test.sql_logger');
        $logger->records = [];
        $this->assertSame([], $provider->snapshot($root)->children);
        $queries = array_values(array_filter($logger->records, static fn (array $row): bool => str_starts_with(ltrim($row['context']['sql'] ?? ''), 'SELECT')));
        $this->assertCount(2, $queries);
        $query = array_values(array_filter($queries, static fn (array $row): bool => str_contains($row['context']['sql'], 'deferred_subagent_child')))[0];
        $plan = $db->fetchAllAssociative('EXPLAIN QUERY PLAN '.$query['context']['sql'], $query['context']['params'] ?? []);
        $detail = implode("\n", array_column($plan, 'detail'));
        $this->assertStringContainsString('SEARCH active USING COVERING INDEX idx_child_active', $detail);
        $this->assertStringContainsString('SEARCH child USING INTEGER PRIMARY KEY', $detail);
        $this->assertStringContainsString('SEARCH batch USING INDEX uniq_deferred_subagent_batch_lifecycle', $detail);
        $this->assertStringNotContainsString('SEARCH batch USING INDEX uniq_deferred_subagent_batch_parent_tool', $detail);
        $this->assertStringNotContainsString('SCAN batch', $detail);
        $this->assertStringNotContainsString('SCAN child', $detail);
    }

    /** @param array<array-key, mixed> $options */
    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    private function reserveChild(string $root, string $tool): string
    {
        $factory = new DeferredSubagentBatchIdentityFactory();
        $child = $factory->childIdentity($root, $tool, 1);
        self::getContainer()->get(DeferredSubagentBatchRepository::class)->reserveBatch(
            lifecycleId: $factory->batchLifecycleId($root, $tool), parentRunId: $root,
            parentTurnNo: 1, parentToolCallId: $tool, parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(1, $child['childRunId'], $child['artifactId'], 'scout', 'task', 'provider/model', 'low'),
        );

        return $child['childRunId'];
    }
}
