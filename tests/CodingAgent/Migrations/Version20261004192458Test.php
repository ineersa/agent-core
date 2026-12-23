<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Migrations;

use DoctrineMigrations\Version20261004192458;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredSubagentBatchLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatch;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\Support\ChildRunFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

final class Version20261004192458Test extends IsolatedKernelTestCase
{
    public function testExistingChildrenReceiveDistinctKeysWithoutChangingCheckpoints(): void
    {
        $container = static::getContainer();
        $repository = $container->get(DeferredSubagentChildRepository::class);
        $entityManager = $container->get('doctrine.orm.default_entity_manager');
        $connection = $entityManager->getConnection();
        foreach (['migration-cache-batch' => null, 'migration-terminal-batch' => new \DateTimeImmutable('2026-10-04')] as $lifecycle => $completedAt) {
            $batch = new DeferredSubagentBatch();
            $batch->lifecycleId = $lifecycle;
            $batch->parentRunId = 'migration-parent';
            $batch->parentToolCallId = $lifecycle;
            $batch->terminalCompletionEnqueuedAt = $completedAt;
            $entityManager->persist($batch);
        }
        $entityManager->flush();

        $repository->insertReservedChild('migration-cache-batch', 'parent', new DeferredSubagentBatchChildIntentDTO(
            'child-one', 'agent_one', 'worker', 'one', 'test/model', 'medium',
        ));
        $repository->insertReservedChild('migration-terminal-batch', 'parent', new DeferredSubagentBatchChildIntentDTO(
            'child-two', 'agent_two', 'worker', 'two', 'test/model', 'medium',
        ));
        $connection->executeStatement('UPDATE deferred_subagent_child SET child_event_cursor = 42, child_lifecycle_projection = ?', ['{"input_tokens":100}']);

        $this->migrateLegacyChildTable();

        $one = $repository->findProviderCacheKey('child-one');
        $two = $repository->findProviderCacheKey('child-two');
        $this->assertNotNull($one);
        $this->assertNotNull($two);
        $this->assertInstanceOf(UuidV7::class, Uuid::fromString($one));
        $this->assertInstanceOf(UuidV7::class, Uuid::fromString($two));
        $this->assertNotSame($one, $two);
        $this->assertSame(42, (int) $connection->fetchOne('SELECT child_event_cursor FROM deferred_subagent_child WHERE child_run_id = ?', ['child-one']));
        $this->assertSame('{"input_tokens":100}', $connection->fetchOne('SELECT child_lifecycle_projection FROM deferred_subagent_child WHERE child_run_id = ?', ['child-one']));
        $this->assertSame(42, (int) $connection->fetchOne('SELECT child_event_cursor FROM deferred_subagent_child WHERE child_run_id = ?', ['child-two']));
        $this->assertSame('{"input_tokens":100}', $connection->fetchOne('SELECT child_lifecycle_projection FROM deferred_subagent_child WHERE child_run_id = ?', ['child-two']));
    }

    #[DataProvider('resumeStates')]
    public function testMigrationPreservesResumeBoundaryDuringActualRecovery(bool $resultCommitted): void
    {
        TestDirectoryIsolation::createHatfieldTree((string) getcwd(), withSessions: true);
        $container = static::getContainer();
        $em = $container->get('doctrine.orm.default_entity_manager');
        $connection = $em->getConnection();
        $parent = $container->get(HatfieldSessionStore::class)->createSession('migration parent');
        ChildRunFixture::parentCall($container, $parent, 'resume-batch');
        foreach (['old-batch', 'resume-batch'] as $lifecycle) {
            $batch = new DeferredSubagentBatch();
            $batch->lifecycleId = $lifecycle;
            $batch->parentRunId = $parent;
            $batch->parentTurnNo = 1;
            $batch->parentToolCallId = $lifecycle;
            $batch->terminalCompletionEnqueuedAt = 'old-batch' === $lifecycle ? new \DateTimeImmutable('2026-10-04') : null;
            $em->persist($batch);
        }
        $em->flush();
        $childId = Uuid::v4()->toRfc4122();
        $repository = $container->get(DeferredSubagentChildRepository::class);
        $repository->insertReservedChild('old-batch', 'parent', new DeferredSubagentBatchChildIntentDTO(
            $childId, 'agent_resume', 'fork', 'old task', 'test/model', 'medium',
        ));
        $store = $container->get(SessionRunEventStore::class);
        PreparedEventStoreSeeder::append($store, RunEvent::forAppend($childId, 1, 'llm_step_completed', [
            'usage' => ['input_tokens' => 100, 'output_tokens' => 10, 'total_tokens' => 110, 'cost' => 0.1],
            'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'old result']]],
        ]));
        $terminal = PreparedEventStoreSeeder::append($store, RunEvent::forAppend($childId, 1, 'agent_end', ['reason' => 'completed']));
        $legacy = new DeferredChildRunLifecycleProjectionDTO(
            RunStatus::Completed, 1, $terminal->seq, 'test/model', 'medium',
            assistantResultText: 'old result', llmStepCount: 1, inputTokens: 100,
            outputTokens: 10, totalTokens: 110, cost: 0.1,
        );
        $connection->update('deferred_subagent_child', [
            'child_event_cursor' => $terminal->seq,
            'child_lifecycle_projection' => $container->get(SerializerInterface::class)->serialize($legacy, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]),
        ], ['child_run_id' => $childId]);
        // Releases with this migration moved the row to the resume.
        $connection->update('deferred_subagent_child', [
            'batch_lifecycle_id' => 'resume-batch', 'terminal_status' => null, 'terminal_completed_at' => null,
            'child_lifecycle_projection' => '{"child_status":"running","child_turn_no":0,"last_committed_seq":'.$terminal->seq.',"model":"test\/model","reasoning":"medium","latest_input_tokens":100}',
        ], ['child_run_id' => $childId]);
        $recovery = $container->get(DeferredSubagentBatchLifecycleService::class);
        if ($resultCommitted) {
            PreparedEventStoreSeeder::append($store, RunEvent::forAppend($childId, 2, 'agent_command_queued', ['kind' => CoreCommandKind::FollowUp]));
            PreparedEventStoreSeeder::append($store, RunEvent::forAppend($childId, 2, 'llm_step_completed', [
                'usage' => ['input_tokens' => 20, 'output_tokens' => 2, 'total_tokens' => 22, 'cost' => 0.02, 'cache_read_tokens' => 18],
                'assistant_message' => ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'resumed result']]],
            ]));
            $recovery->advance('resume-batch');
        }
        $before = $connection->fetchAssociative('SELECT child_event_cursor, child_lifecycle_projection, projection_version FROM deferred_subagent_child WHERE child_run_id = ?', [$childId]);
        $this->migrateLegacyChildTable();
        $em->clear();
        $afterMigration = $connection->fetchAssociative('SELECT child_event_cursor, child_lifecycle_projection, projection_version FROM deferred_subagent_child WHERE child_run_id = ?', [$childId]);
        $recovery->advance('resume-batch');
        $projection = $repository->findByChildRunId($childId)?->childLifecycleProjection;
        $this->assertNotNull($projection);
        $this->assertSame(RunStatus::Running, $projection->childStatus);
        $this->assertSame($resultCommitted ? 20 : 0, $projection->inputTokens);
        $this->assertSame($resultCommitted ? 2 : 0, $projection->outputTokens);
        $this->assertSame($resultCommitted ? 22 : 0, $projection->totalTokens);
        $this->assertSame($resultCommitted ? 1 : 0, $projection->llmStepCount);
        $this->assertSame($resultCommitted ? 0.02 : null, $projection->cost);
        $this->assertSame($resultCommitted ? 'resumed result' : null, $projection->assistantResultText);
        $this->assertNull($projection->cacheInputTokens);
        $this->assertNull($projection->cacheReadTokens);
        $this->assertSame($before, $afterMigration);
        $key = $repository->findProviderCacheKey($childId);
        $this->assertNotNull($key);
        $this->assertInstanceOf(UuidV7::class, Uuid::fromString($key));
    }

    public static function resumeStates(): iterable
    {
        yield 'follow-up not yet observed' => [false];
        yield 'resumed LLM result already observed' => [true];
    }

    private function migrateLegacyChildTable(): void
    {
        $connection = static::getContainer()->get('doctrine.orm.default_entity_manager')->getConnection();
        // Columns this historical migration copies and a later one removed.
        $connection->executeStatement('ALTER TABLE deferred_subagent_child ADD COLUMN batch_index INTEGER NOT NULL DEFAULT 1');
        $connection->executeStatement("ALTER TABLE deferred_subagent_child ADD COLUMN launch_status VARCHAR(32) NOT NULL DEFAULT 'launched'");
        $connection->executeStatement('ALTER TABLE deferred_subagent_child ADD COLUMN started_at DATETIME DEFAULT NULL');
        $down = new Version20261004192458($connection, new NullLogger());
        $down->down($connection->createSchemaManager()->introspectSchema());
        foreach ($down->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        $up = new Version20261004192458($connection, new NullLogger());
        $up->up($connection->createSchemaManager()->introspectSchema());
        foreach ($up->getSql() as $query) {
            $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        // The rebuild dropped a column that a later migration adds.
        $connection->executeStatement('ALTER TABLE deferred_subagent_child ADD COLUMN agent_id VARCHAR(32) DEFAULT NULL');
    }
}
