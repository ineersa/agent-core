<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Migrations;

use DoctrineMigrations\Version20261222044009;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Psr\Log\NullLogger;

final class SubagentTablesUpgradeTest extends PerMethodIsolatedKernelTestCase
{
    /** The rows were written by 0.4.3: a child whose timed-out resume took over its row, and an unfinished call. */
    public function testRowsOf043StayReadable(): void
    {
        $connection = self::getContainer()->get('doctrine')->getConnection();
        $migrate = static function (string $direction) use ($connection): void {
            $migration = new Version20261222044009($connection, new NullLogger());
            $migration->{$direction}($connection->createSchemaManager()->introspectSchema());
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        };
        $migrate('down');
        $tables = json_decode((string) file_get_contents(\dirname(__DIR__).'/Fixtures/upgrade-0.4.3/subagent-tables.json'), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($tables as $table => $rows) {
            foreach ($rows as $row) {
                $connection->insert($table, $row);
            }
        }
        $migrate('up');

        $batches = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        [$launch, $resume, $unfinished] = array_column($tables['deferred_subagent_batch'], 'lifecycle_id');
        [$resumedChild, $runningChild] = $tables['deferred_subagent_child'];
        $this->assertNull($batches->findByLifecycleId($launch)?->child, '0.4.3 moved the row to the resume.');
        $this->assertSame(DeferredSubagentInterruptionKindEnum::Timeout, $batches->findByLifecycleId($resume)?->interruptionKind);
        $this->assertSame($resumedChild['task'], $batches->findByLifecycleId($resume)->child()->task);
        $this->assertSame($resume, $batches->findLatestOfChild($resumedChild['child_run_id'])?->lifecycleId);
        $this->assertSame([$unfinished], array_column($batches->findUnfinishedHeadersByParentRunId('2'), 'lifecycleId'));
        $this->assertSame($runningChild['child_run_id'], $batches->findByLifecycleId($unfinished)?->child()->childRunId);
        $this->assertSame([[$resumedChild['task'], $resumedChild['child_run_id']]], array_map(
            static fn (array $row): array => [$row['task'], $row['child_run_id']], $batches->findOwnedChildStatuses('1', includeHistory: true),
        ));
    }
}
