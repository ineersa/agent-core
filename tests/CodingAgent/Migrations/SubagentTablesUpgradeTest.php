<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Migrations;

use DoctrineMigrations\Version20261222185225;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Domain\Command\CoreCommandKind;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Execution\AgentResumeConsumptionPolicy;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredSubagentBatchLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Psr\Log\NullLogger;

final class SubagentTablesUpgradeTest extends PerMethodIsolatedKernelTestCase
{
    /** The rows were written by 0.4.3: a child whose timed-out resume took over its row, and an unfinished call. */
    public function testRowsOf043StayReadable(): void
    {
        $connection = self::getContainer()->get('doctrine')->getConnection();
        $migrate = static function (string $direction) use ($connection): void {
            $migration = new Version20261222185225($connection, new NullLogger());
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

        // A continuation that waits in a child's mailbox during the upgrade runs, unless its call was interrupted.
        $continuation = static fn (string $child, string $lifecycleId): PendingCommand => new PendingCommand(
            $child, CoreCommandKind::FollowUp, hash('sha256', $child.'|agent-resume-'.$lifecycleId),
            ['message' => ['role' => 'user', 'content' => [], 'metadata' => ['agent_task' => ['artifact_id' => 'agent']]]],
        );
        $policy = self::getContainer()->get(AgentResumeConsumptionPolicy::class);
        $running = $runningChild['child_run_id'];
        $this->assertNull($policy->prepare(new RunState($running, RunStatus::Completed), $continuation($running, $unfinished)));
        $this->assertNotNull($policy->prepare(new RunState($resumedChild['child_run_id'], RunStatus::Completed), $continuation($resumedChild['child_run_id'], $resume)));

        // Old children have no agent_id. The unfinished call, whose deadline passed, still gets its one result.
        $children = self::getContainer()->get(DeferredSubagentChildRepository::class);
        $this->assertNull($children->findEntry($runningChild['child_run_id'])?->agentId);
        $call = $tables['deferred_subagent_batch'][2];
        $sessions = self::getContainer()->get(HatfieldSessionStore::class);
        $this->assertSame(['1', '2'], [$sessions->createSession('first'), $sessions->createSession('second')]);
        $correlation = new DeferredToolCompletionCorrelation($unfinished, '2', (int) $call['parent_turn_no'], 'step', 1, 'key', $call['parent_tool_call_id'], 'subagent', [], 0);
        TestToolBatchRegistration::registerDeferredInvocation(self::getContainer()->get(ToolBatchStoreInterface::class), $correlation);
        self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class)->registerPending($correlation);
        PreparedEventStoreSeeder::appendMany(self::getContainer()->get(PreparedTransitionEventStoreInterface::class), [
            RunEvent::forAppend('2', 0, 'run_started'),
            RunEvent::forAppend('2', (int) $call['parent_turn_no'], 'llm_step_completed', ['step_id' => 'step', 'assistant_message' => ['tool_calls' => [['id' => $call['parent_tool_call_id']]]]]),
        ]);
        self::getContainer()->get(DeferredSubagentBatchLifecycleService::class)->advance($unfinished);
        $settled = $batches->findByLifecycleId($unfinished);
        $this->assertSame(DeferredSubagentInterruptionKindEnum::Timeout, $settled?->interruptionKind);
        $this->assertNotNull($settled->terminalCompletionEnqueuedAt);
        $this->assertSame(AgentArtifactStatusEnum::Failed, $children->findEntry($runningChild['child_run_id'])?->status);
    }
}
