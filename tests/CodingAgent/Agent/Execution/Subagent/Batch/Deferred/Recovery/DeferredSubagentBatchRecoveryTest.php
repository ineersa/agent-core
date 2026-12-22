<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\Batch\Deferred\Recovery;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Pipeline\ToolExecutionEndPayloadCodec;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Extension\AfterTurnCommitEventSummary;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Tests\Support\AttributeSerializerValidatorTestFactory;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactRegistry;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunEventStoreFactory;
use Ineersa\CodingAgent\Agent\Artifact\OwnedRunIdsProvider;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption\DeferredSubagentBatchInterruptionService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Interruption\InterruptDeferredSubagentBatchMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredSubagentBatchLifecycleDeliveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation\ObserveDeferredSubagentBatchChildTurnHandler;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Observation\ObserveDeferredSubagentBatchChildTurnMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Recovery\DeferredSubagentBatchRecoveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Recovery\DeferredSubagentBatchRunControlWorkerStartedSubscriber;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Recovery\RecoverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunEventProjector;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatch;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Runtime\Messenger\PendingTransitionRecoverySubscriber;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\SqlLoggingKernel;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

#[Group('db')]
final class DeferredSubagentBatchRecoveryTest extends IsolatedKernelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        TestDirectoryIsolation::createHatfieldTree((string) getcwd(), withSessions: true);
    }

    #[DataProvider('gapRecoveryCases')]
    public function testGapRecoveryReconcilesChildWithFreshVersionsAndDuplicateNoOp(bool $parentSettled): void
    {
        /** @var DeferredSubagentBatchRepository $batchRepo */
        $batchRepo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        /** @var DeferredSubagentChildRepository $childRepo */
        $childRepo = self::getContainer()->get(DeferredSubagentChildRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $c = self::getContainer();
        $parent = $c->get(HatfieldSessionStore::class)->createSession('gap recovery');
        $tool = 'tool-batch-gap';
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $c1 = $factory->childIdentity($parent, $tool, 1);
        $batchRepo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 1,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(batchIndex: 1, childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 'g-one', task: 'G1', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $batchRepo->applyLaunchSuccessState($parent, $tool, $lifecycle, new \DateTimeImmutable());

        $child1Entity = $childRepo->findEntityByBatchLifecycleAndIndex($lifecycle, 1);
        $this->assertNotNull($child1Entity);
        $batchRepo->applyBatchChildLifecycleProjection(
            batchLifecycleId: $lifecycle,
            batchIndex: 1,
            projection: $childRepo->decodeChildLifecycleProjection([
                'model' => 'deepseek/deepseek-v4-flash',
                'reasoning' => 'medium',
                'child_status' => 'running',
                'child_turn_no' => 1,
                'last_committed_seq' => 1,
                'input_tokens' => 1,
            ]),
            childEventCursor: 1,
            expectedChildProjectionVersion: $child1Entity->projectionVersion,
            expectedBatchProjectionVersion: $batchRepo->findByLifecycleId($lifecycle)->projectionVersion,
            bumpAggregateRevision: false,
        );

        if ($parentSettled) {
            $batchRepo->persistInterruptionIntent($lifecycle, DeferredSubagentInterruptionKindEnum::ParentCancelled, new \DateTimeImmutable(), $batchRepo->findByLifecycleId($lifecycle)->projectionVersion);
            $batchRepo->markTerminalCompletionEnqueued($lifecycle, new \DateTimeImmutable(), $batchRepo->findByLifecycleId($lifecycle)->projectionVersion);
        }
        $c->get(AgentArtifactRegistry::class)->create($parent, $c1['artifactId'], $c1['childRunId'], 'g-one');
        $ownership = $c->get(OwnedRunIdsProvider::class);
        $this->assertSame([$parent, $c1['childRunId']], $ownership->forOwner($parent));
        $events = $c->get(PreparedTransitionEventStoreInterface::class);
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($c1['childRunId'], 1, 'turn_advanced', ['turn_no' => 1]));
        $endSeq = 3;
        $reason = $parentSettled ? 'cancelled' : 'completed';
        PreparedEventStoreSeeder::commitBeforePublication($c, $c1['childRunId'], 1, [
            RunEvent::forAppend($c1['childRunId'], 2, 'turn_advanced', ['turn_no' => 2]),
            RunEvent::forAppend($c1['childRunId'], 2, 'agent_end', ['reason' => $reason]),
        ]);

        $bus = new TestMessageBus();
        $observe = new ObserveDeferredSubagentBatchChildTurnHandler(
            $batchRepo,
            $childRepo,
            new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer())),
            new TestLogger(),
            $bus,
        );
        $observe(new ObserveDeferredSubagentBatchChildTurnMessage(
            $lifecycle,
            1,
            $c1['childRunId'],
            RunStatus::from($reason),
            2,
            [new AfterTurnCommitEventSummary($endSeq, RunEventTypeEnum::AgentEnd->value, ['reason' => $reason])],
            predecessorSequence: 2,
        ));

        $child1AfterGap = $childRepo->findEntityByBatchLifecycleAndIndex($lifecycle, 1);
        $this->assertSame(1, $child1AfterGap?->childEventCursor);
        $this->assertInstanceOf(RecoverDeferredSubagentBatchLifecycleMessage::class, $bus->messages[0]);

        $batchBeforeRecovery = $batchRepo->findByLifecycleId($lifecycle);
        $this->assertSame(0, $batchBeforeRecovery->aggregateProgressRevision);

        $recoveryBus = new TestMessageBus();
        $recovery = new DeferredSubagentBatchRecoveryService(
            $batchRepo,
            $childRepo,
            self::getContainer()->get(AgentChildRunEventStoreFactory::class),
            new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer())),
            $recoveryBus,
        );
        if ($parentSettled) {
            try {
                $recovery->recover($lifecycle);
                $this->fail('A pending child transition cannot be treated as an empty tail.');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('requires coordination recovery', $error->getMessage());
            }
            $this->assertSame(1, $childRepo->findEntityByBatchLifecycleAndIndex($lifecycle, 1)->childEventCursor);
        }
        $startup = new PendingTransitionRecoverySubscriber($events, $c->get(PendingTransitionRecovery::class), $c->get(RunLockManager::class), $ownership, $parent, new TestLogger());
        $startup->onStarted(new WorkerStartedEvent(new Worker(['run_control' => new InMemoryTransport()], new TestMessageBus())));
        $this->assertSame(3, $events->latestSequenceFor($c1['childRunId']));
        $sql = self::getContainer()->get('test.sql_logger');
        $sql->records = [];
        $recovery->recover($lifecycle);
        $childReads = array_filter($sql->records, static fn (array $row): bool => str_starts_with($row['context']['sql'] ?? '', 'SELECT') && str_contains($row['context']['sql'], 'deferred_subagent_child'));
        $this->assertCount(2, $childReads, 'One identity list and one fresh cursor read; headers must not fetch children.');

        $child1Recovered = $childRepo->findEntityByBatchLifecycleAndIndex($lifecycle, 1);
        $this->assertSame($endSeq, $child1Recovered?->childEventCursor);
        $this->assertSame($reason, $child1Recovered?->childLifecycleProjection['child_status'] ?? null);
        $this->assertSame($reason, $child1Recovered?->terminalStatus);
        $this->assertNotNull($child1Recovered?->terminalCompletedAt);

        $batchAfterRecovery = $batchRepo->findByLifecycleId($lifecycle);
        $expectedRevision = $parentSettled ? 0 : 1;
        $this->assertSame($expectedRevision, $batchAfterRecovery->aggregateProgressRevision);
        $this->assertEquals($batchBeforeRecovery->terminalCompletionEnqueuedAt, $batchAfterRecovery->terminalCompletionEnqueuedAt);
        if ($parentSettled) {
            $this->assertNotNull($batchBeforeRecovery->terminalCompletionEnqueuedAt);
            $this->assertSame([], $recoveryBus->messages);
        } else {
            $this->assertInstanceOf(DeliverDeferredSubagentBatchLifecycleMessage::class, $recoveryBus->messages[0]);
        }

        $recovery->recover($lifecycle);
        $child1Dup = $childRepo->findEntityByBatchLifecycleAndIndex($lifecycle, 1);
        $this->assertSame($endSeq, $child1Dup?->childEventCursor);
        $batchDup = $batchRepo->findByLifecycleId($lifecycle);
        $this->assertSame($expectedRevision, $batchDup->aggregateProgressRevision);
    }

    public static function gapRecoveryCases(): array
    {
        return ['open parent' => [false], 'parent cancellation already settled' => [true]];
    }

    public function testRecoveryRereadsInterruptionHeaderBeforeReadingChildCursor(): void
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $repo->reserveBatch('header-race', 'header-parent', 1, 'header-tool', 0, new \DateTimeImmutable('+1 hour'),
            new DeferredSubagentBatchChildIntentDTO(1, 'header-child', 'header-artifact', 'worker', 'task', 'model', 'medium'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $listener = new class($em->getConnection()) {
            public bool $fired = false;

            public function __construct(private Connection $connection)
            {
            }

            public function postLoad(PostLoadEventArgs $event): void
            {
                $entity = $event->getObject();
                if ($this->fired || !$entity instanceof DeferredSubagentBatch) {
                    return;
                }
                $this->fired = true;
                $this->connection->executeStatement('UPDATE deferred_subagent_batch SET interruption_kind = ?, projection_version = projection_version + 1 WHERE lifecycle_id = ?', [DeferredSubagentInterruptionKindEnum::ParentCancelled->value, $entity->lifecycleId]);
            }
        };
        $bus = new TestMessageBus();
        $recovery = new DeferredSubagentBatchRecoveryService($repo,
            self::getContainer()->get(DeferredSubagentChildRepository::class),
            self::getContainer()->get(AgentChildRunEventStoreFactory::class),
            self::getContainer()->get(DeferredChildRunEventProjector::class), $bus);
        $em->getEventManager()->addEventListener([Events::postLoad], $listener);
        try {
            $recovery->recover('header-race');
        } finally {
            $em->getEventManager()->removeEventListener([Events::postLoad], $listener);
        }
        $this->assertTrue($listener->fired);
        $this->assertCount(1, $bus->messages);
        $this->assertInstanceOf(InterruptDeferredSubagentBatchMessage::class, $bus->messages[0]);
        $this->assertSame(DeferredSubagentInterruptionKindEnum::ParentCancelled, $bus->messages[0]->kind);
        $this->assertSame(0, (int) $em->getConnection()->fetchOne('SELECT child_event_cursor FROM deferred_subagent_child WHERE batch_lifecycle_id = ?', ['header-race']));
    }

    public function testWorkerStartScopesRecoveryAndResumesDeadlineOrInterruption(): void
    {
        /** @var DeferredSubagentBatchRepository $batchRepo */
        $batchRepo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('batch worker recovery');
        $otherParent = 'parent-batch-other-'.bin2hex(random_bytes(2));
        $deadline = new \DateTimeImmutable('+300 seconds');

        $unfinishedTool = 'tool-unfinished';
        $unfinishedLifecycle = $factory->batchLifecycleId($sessionId, $unfinishedTool);
        $u1 = $factory->childIdentity($sessionId, $unfinishedTool, 1);
        $batchRepo->reserveBatch(
            lifecycleId: $unfinishedLifecycle,
            parentRunId: $sessionId,
            parentTurnNo: 1,
            parentToolCallId: $unfinishedTool,
            parentOrderIndex: 0,
            deadlineAt: $deadline,
            childIntent: new DeferredSubagentBatchChildIntentDTO(batchIndex: 1, childRunId: $u1['childRunId'], artifactId: $u1['artifactId'], agentName: 'w-one', task: 'W1', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $batchRepo->applyLaunchSuccessState($sessionId, $unfinishedTool, $unfinishedLifecycle, new \DateTimeImmutable());

        $reservedTool = 'tool-reserved';
        $reservedLifecycle = $factory->batchLifecycleId($sessionId, $reservedTool);
        $r1 = $factory->childIdentity($sessionId, $reservedTool, 1);
        $batchRepo->reserveBatch(
            lifecycleId: $reservedLifecycle,
            parentRunId: $sessionId,
            parentTurnNo: 1,
            parentToolCallId: $reservedTool,
            parentOrderIndex: 1,
            deadlineAt: $deadline,
            childIntent: new DeferredSubagentBatchChildIntentDTO(batchIndex: 1, childRunId: $r1['childRunId'], artifactId: $r1['artifactId'], agentName: 'w-res', task: 'WR', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );

        $interruptTool = 'tool-interrupt';
        $interruptLifecycle = $factory->batchLifecycleId($sessionId, $interruptTool);
        $i1 = $factory->childIdentity($sessionId, $interruptTool, 1);
        $batchRepo->reserveBatch(
            lifecycleId: $interruptLifecycle,
            parentRunId: $sessionId,
            parentTurnNo: 1,
            parentToolCallId: $interruptTool,
            parentOrderIndex: 2,
            deadlineAt: $deadline,
            childIntent: new DeferredSubagentBatchChildIntentDTO(batchIndex: 1, childRunId: $i1['childRunId'], artifactId: $i1['artifactId'], agentName: 'w-int', task: 'WI', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $batchRepo->applyLaunchSuccessState($sessionId, $interruptTool, $interruptLifecycle, new \DateTimeImmutable());
        $interruptBatch = $batchRepo->findByLifecycleId($interruptLifecycle);
        $batchRepo->persistInterruptionIntent(
            $interruptLifecycle,
            DeferredSubagentInterruptionKindEnum::ParentCancelled,
            new \DateTimeImmutable(),
            $interruptBatch->projectionVersion,
        );

        $otherTool = 'tool-other';
        $otherLifecycle = $factory->batchLifecycleId($otherParent, $otherTool);
        $o1 = $factory->childIdentity($otherParent, $otherTool, 1);
        $batchRepo->reserveBatch(
            lifecycleId: $otherLifecycle,
            parentRunId: $otherParent,
            parentTurnNo: 1,
            parentToolCallId: $otherTool,
            parentOrderIndex: 0,
            deadlineAt: $deadline,
            childIntent: new DeferredSubagentBatchChildIntentDTO(batchIndex: 1, childRunId: $o1['childRunId'], artifactId: $o1['artifactId'], agentName: 'w-oth', task: 'WO', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $batchRepo->applyLaunchSuccessState($otherParent, $otherTool, $otherLifecycle, new \DateTimeImmutable());

        $deferred = self::getContainer()->get(DeferredToolCompletionRepositoryInterface::class);
        $unfinishedCorrelation = new DeferredToolCompletionCorrelation(
            deferredId: $unfinishedLifecycle,
            runId: $sessionId,
            turnNo: 1,
            stepId: 'turn-1-tools-1',
            attempt: 1,
            idempotencyKey: 'idem-unfinished',
            toolCallId: $unfinishedTool,
            toolName: 'subagent',
            arguments: [],
            orderIndex: 0,
            mode: 'parallel',
        );
        $interruptCorrelation = new DeferredToolCompletionCorrelation(
            deferredId: $interruptLifecycle,
            runId: $sessionId,
            turnNo: 1,
            stepId: 'turn-1-tools-1',
            attempt: 1,
            idempotencyKey: 'idem-interrupt',
            toolCallId: $interruptTool,
            toolName: 'subagent',
            arguments: [],
            orderIndex: 2,
            mode: 'parallel',
        );
        TestToolBatchRegistration::registerDeferredInvocations(self::getContainer()->get(ToolBatchStoreInterface::class), $unfinishedCorrelation, $interruptCorrelation);
        $deferred->registerPending($unfinishedCorrelation);
        $deferred->registerPending($interruptCorrelation);

        $wrongTransportBus = new TestMessageBus();
        $wrongTransportSubscriber = new DeferredSubagentBatchRunControlWorkerStartedSubscriber(
            $batchRepo,
            $deferred,
            $wrongTransportBus,
            $sessionId,
            $this->interruptionsOn($wrongTransportBus, new MockClock(new \DateTimeImmutable('2026-01-01 00:00:00'))),
        );
        $wrongWorker = new Worker(['tool' => new InMemoryTransport()], $wrongTransportBus);
        $wrongWorker->getMetadata()->set(['transportNames' => ['tool']]);
        $wrongTransportSubscriber(new WorkerStartedEvent($wrongWorker));
        $this->assertCount(0, $wrongTransportBus->messages);

        $unknownSessionBus = new TestMessageBus();
        $unknownSessionSubscriber = new DeferredSubagentBatchRunControlWorkerStartedSubscriber(
            $batchRepo,
            $deferred,
            $unknownSessionBus,
            'unknown',
            $this->interruptionsOn($unknownSessionBus, new MockClock(new \DateTimeImmutable('2026-01-01 00:00:00'))),
        );
        $unknownWorker = new Worker(['run_control' => new InMemoryTransport()], $unknownSessionBus);
        $unknownWorker->getMetadata()->set(['transportNames' => ['run_control']]);
        $unknownSessionSubscriber(new WorkerStartedEvent($unknownWorker));
        $this->assertCount(0, $unknownSessionBus->messages);

        $stampBus = new StampCapturingMessageBus();
        $clock = new MockClock(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $subscriber = new DeferredSubagentBatchRunControlWorkerStartedSubscriber(
            $batchRepo,
            $deferred,
            $stampBus,
            $sessionId,
            $this->interruptionsOn($stampBus, $clock),
        );
        $worker = new Worker(['run_control' => new InMemoryTransport()], $stampBus);
        $worker->getMetadata()->set(['transportNames' => ['run_control']]);
        $subscriber(new WorkerStartedEvent($worker));

        $recoverIds = [];
        $interruptKinds = [];
        foreach ($stampBus->messages as $idx => $message) {
            if ($message instanceof RecoverDeferredSubagentBatchLifecycleMessage) {
                $recoverIds[] = $message->batchLifecycleId;
            }
            if ($message instanceof InterruptDeferredSubagentBatchMessage) {
                $interruptKinds[$message->batchLifecycleId] = $message->kind;
                if (DeferredSubagentInterruptionKindEnum::Timeout === $message->kind) {
                    $this->assertArrayHasKey($idx, $stampBus->stampsByIndex);
                    $delay = $this->extractDelayMs($stampBus->stampsByIndex[$idx]);
                    $this->assertGreaterThan(0, $delay);
                }
            }
        }

        $this->assertContains($unfinishedLifecycle, $recoverIds);
        $this->assertContains($reservedLifecycle, $recoverIds);
        $this->assertContains($interruptLifecycle, $recoverIds);
        $this->assertNotContains($otherLifecycle, $recoverIds);
        // Recovery redispatches a claimed interruption; the start-up scan does not send it twice.
        $this->assertArrayNotHasKey($interruptLifecycle, $interruptKinds);
        $this->assertSame(DeferredSubagentInterruptionKindEnum::Timeout, $interruptKinds[$unfinishedLifecycle] ?? null);
        $this->assertArrayNotHasKey($reservedLifecycle, $interruptKinds);

        $interruptRecoveryBus = new TestMessageBus();
        $interruptRecovery = new DeferredSubagentBatchRecoveryService(
            $batchRepo,
            self::getContainer()->get(DeferredSubagentChildRepository::class),
            self::getContainer()->get(AgentChildRunEventStoreFactory::class),
            new DeferredChildRunEventProjector(AttributeSerializerValidatorTestFactory::denormalizer(), new ToolExecutionEndPayloadCodec(AttributeSerializerValidatorTestFactory::serializer())),
            $interruptRecoveryBus,
        );
        $interruptRecovery->recover($interruptLifecycle);
        $this->assertCount(1, $interruptRecoveryBus->messages);
        $this->assertInstanceOf(InterruptDeferredSubagentBatchMessage::class, $interruptRecoveryBus->messages[0]);
        $this->assertSame(DeferredSubagentInterruptionKindEnum::ParentCancelled, $interruptRecoveryBus->messages[0]->kind);
    }

    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    private function interruptionsOn(MessageBusInterface $bus, ClockInterface $clock): DeferredSubagentBatchInterruptionService
    {
        $c = self::getContainer();

        return new DeferredSubagentBatchInterruptionService($c->get(DeferredSubagentBatchRepository::class), $c->get(DeferredSubagentBatchLifecycleDeliveryService::class), $this->createStub(AgentRunnerInterface::class), $c->get(DeferredToolCompletionRepositoryInterface::class), $bus, new TestLogger(), $c->get(DeferredSubagentBatchRecoveryService::class), $clock);
    }

    /**
     * @param list<object> $stamps
     */
    private function extractDelayMs(array $stamps): int
    {
        foreach ($stamps as $stamp) {
            if ($stamp instanceof DelayStamp) {
                return $stamp->getDelay();
            }
        }

        return 0;
    }
}

final class StampCapturingMessageBus implements MessageBusInterface
{
    /** @var list<object> */
    public array $messages = [];

    /** @var array<int, list<object>> */
    public array $stampsByIndex = [];

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $this->messages[] = $message;
        $this->stampsByIndex[\count($this->messages) - 1] = $stamps;

        return new Envelope($message, $stamps);
    }
}
