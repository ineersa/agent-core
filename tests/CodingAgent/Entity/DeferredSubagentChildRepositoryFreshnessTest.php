<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Entity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChild;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Child cursor and status reads must use committed values. A resume reads the child
 * row through its own invocation and does not change it.
 */
#[Group('db')]
final class DeferredSubagentChildRepositoryFreshnessTest extends IsolatedKernelTestCase
{
    private DeferredSubagentBatchRepository $batchRepository;
    private DeferredSubagentChildRepository $childRepository;
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private DeferredSubagentBatchIdentityFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var DeferredSubagentBatchRepository $batchRepository */
        $batchRepository = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $this->batchRepository = $batchRepository;

        /** @var DeferredSubagentChildRepository $childRepository */
        $childRepository = self::getContainer()->get(DeferredSubagentChildRepository::class);
        $this->childRepository = $childRepository;

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.default_entity_manager');
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $this->factory = new DeferredSubagentBatchIdentityFactory();
    }

    #[Test]
    public function findByChildRunIdSeesCursorCommittedOutsideIdentityMap(): void
    {
        [$lifecycle, $childRunId] = $this->reserveOneChild('parent-child-fresh-cursor', 'tool-child-fresh-cursor');

        $before = $this->childRepository->findByChildRunId($childRunId);
        $this->assertNotNull($before);
        $this->assertSame(0, $before->childEventCursor);

        $managed = $this->entityManager->getRepository(DeferredSubagentChild::class)->findOneBy([
            'childRunId' => $childRunId,
        ]);
        $this->assertInstanceOf(DeferredSubagentChild::class, $managed);

        $this->connection->executeStatement(
            'UPDATE deferred_subagent_child
             SET child_event_cursor = :cursor,
                 updated_at = :now,
                 projection_version = projection_version + 1
             WHERE child_run_id = :child_run_id',
            [
                'cursor' => 17,
                'now' => '2026-09-16 14:00:00',
                'child_run_id' => $childRunId,
            ],
        );

        $after = $this->childRepository->findByChildRunId($childRunId);
        $this->assertNotNull($after);
        $this->assertSame(17, $after->childEventCursor);
        $this->assertSame(0, $managed->childEventCursor);
        $this->assertTrue($this->entityManager->contains($managed));

        $this->assertSame(17, $this->batchRepository->findByLifecycleId($lifecycle)?->child?->childEventCursor);
    }

    #[Test]
    public function childSnapshotsDoNotPopulateTheIdentityMap(): void
    {
        [$lifecycle, $childRunId] = $this->reserveOneChild('parent-child-snapshot', 'tool-child-snapshot');
        $this->entityManager->clear();

        for ($round = 0; $round < 128; ++$round) {
            $child = $this->childRepository->findByChildRunId($childRunId);
            $this->assertNotNull($child);
            $this->assertEquals($child, $this->batchRepository->findByLifecycleId($lifecycle)?->child);
            $this->assertNotNull($this->childRepository->findProviderCacheKey($childRunId));
            $this->assertSame([], $this->entityManager->getUnitOfWork()->getIdentityMap());
        }

        $this->assertNull($this->childRepository->findByChildRunId('missing-child'));
        $this->assertNull($this->childRepository->findProviderCacheKey('missing-child'));
    }

    #[Test]
    public function resumeStartsAFreshProjectionAndLeavesTheChildRowToItsNextEvent(): void
    {
        [$launch, $childRunId] = $this->reserveOneChild('parent-resume', 'tool-launch');
        $projection = [
            'child_status' => 'completed', 'child_turn_no' => 7, 'last_committed_seq' => 42, 'model' => 'deepseek/deepseek-v4-flash', 'reasoning' => 'medium',
            'input_tokens' => 30, 'latest_input_tokens' => 12345, 'context_window' => 200000, 'cache_input_tokens' => 30, 'cache_read_tokens' => 18, 'assistant_result_text' => 'Report A',
        ];
        $this->connection->update('deferred_subagent_child', [
            'child_lifecycle_projection' => json_encode($projection, \JSON_THROW_ON_ERROR), 'child_event_cursor' => 42,
            'terminal_status' => 'completed', 'terminal_completed_at' => '2026-09-16 14:01:00',
        ], ['child_run_id' => $childRunId]);
        $stored = fn (): array|false => $this->connection->fetchAssociative('SELECT * FROM deferred_subagent_child');
        $before = $stored();
        $artifact = $this->factory->childIdentity('parent-resume', 'tool-launch')['artifactId'];
        $intent = new DeferredSubagentBatchChildIntentDTO($childRunId, $artifact, 'fresh-agent', 'resume task', 'deepseek/deepseek-v4-flash', 'medium', resumeAfterSequence: 43);
        $reserve = fn (string $tool) => $this->batchRepository->reserveBatch($this->factory->batchLifecycleId('parent-resume', $tool), 'parent-resume', 2, $tool, 0, new \DateTimeImmutable('+600 seconds'), $intent);

        $resume = $reserve('tool-resume');
        $this->assertEquals($resume, $reserve('tool-resume'), 'A repeated reservation is the same invocation.');
        $child = $resume->child();
        $this->assertSame(['resume task', 43, null, null], [$child->task, $child->childEventCursor, $child->terminalStatus, $child->terminalCompletedAt]);
        $fresh = $child->childLifecycleProjection;
        $this->assertSame([RunStatus::Running, 43, 12345, 200000, 0, 30, 18, null], [
            $fresh->childStatus, $fresh->lastCommittedSeq, $fresh->latestInputTokens, $fresh->contextWindow, $fresh->inputTokens, $fresh->cacheInputTokens, $fresh->cacheReadTokens, $fresh->assistantResultText,
        ]);
        $this->assertSame($before, $stored(), 'The row still describes the invocation before.');
        $this->assertSame($resume->lifecycleId, $this->childRepository->findLatestLifecycleId($childRunId));

        // A resume that failed is not the child's current invocation; the next one is.
        $this->batchRepository->applyLaunchFailure($resume->lifecycleId);
        $this->assertSame($launch, $this->childRepository->findLatestLifecycleId($childRunId));
        $next = $reserve('tool-resume-again');
        $this->assertSame($next->lifecycleId, $this->childRepository->findLatestLifecycleId($childRunId));

        // The first event after the resume moves the row on, for the launch too.
        $this->batchRepository->applyBatchChildLifecycleProjection($next->lifecycleId, new DeferredChildRunLifecycleProjectionDTO(RunStatus::Running, 8, 44, 'test/model', 'medium'), $next->child()->projectionVersion, $next->projectionVersion);
        $row = $stored();
        $this->assertSame([$launch, 'fresh task', 44, null, null], [$row['batch_lifecycle_id'], $row['task'], (int) $row['child_event_cursor'], $row['terminal_status'], $row['terminal_completed_at']]);
    }

    #[Test]
    public function everyChildOfAParentKeepsItsOwnAgentId(): void
    {
        $agentId = fn (string $run): ?string => $this->childRepository->findEntry($run)?->agentId;
        [, $first] = $this->reserveOneChild('known-parent', 'one');
        [, $second] = $this->reserveOneChild('known-parent', 'two');
        [, $other] = $this->reserveOneChild('other-parent', 'one');
        $this->reserveOneChild('known-parent', 'one');

        // Frozen: a changed derivation would rename the handles models already hold.
        $this->assertSame(['camel-6184', 'caribou-4103'], [$agentId($first), $agentId($second)]);
        $this->assertSame([$first, $second], $this->childRepository->findChildRunIds('known-parent'));
        $this->assertSame($second, $this->childRepository->findEntryByAgentId('known-parent', 'caribou-4103')?->agentRunId);
        $this->assertNull($this->childRepository->findEntryByAgentId('known-parent', $agentId($other)), 'A handle names only a child of its own parent.');

        // Children launched by 0.4.3 have no agent_id; later siblings still get one of their own.
        $this->connection->update('deferred_subagent_child', ['agent_id' => null], ['child_run_id' => $first]);
        [, $third] = $this->reserveOneChild('known-parent', 'three');
        $this->assertNull($agentId($first));
        $this->assertSame('cheetah-2022', $agentId($third));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function reserveOneChild(string $parent, string $tool): array
    {
        $lifecycle = $this->factory->batchLifecycleId($parent, $tool);
        $child = $this->factory->childIdentity($parent, $tool);
        $this->batchRepository->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 1,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(
                childRunId: $child['childRunId'],
                artifactId: $child['artifactId'],
                agentName: 'fresh-agent',
                task: 'fresh task',
                launchModel: 'deepseek/deepseek-v4-flash',
                launchReasoning: 'medium',
            ),
        );

        return [$lifecycle, $child['childRunId']];
    }
}
