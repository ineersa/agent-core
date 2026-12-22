<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution\Subagent\Batch\Deferred\Recovery;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionRepositoryInterface;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Artifact\OwnedRunIdsProvider;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Completion\DeferredSubagentBatchCompletionService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchIdentityFactory;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredSubagentBatchLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Progress\DeferredSubagentBatchProgressDeliveryService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Recovery\DeferredSubagentBatchRunControlWorkerStartedSubscriber;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunEventProjector;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredChildRunLifecycleProjectionDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Deferred\DeferredSubagentInterruptionKindEnum;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Kernel;
use Ineersa\CodingAgent\Runtime\Messenger\PendingTransitionRecoverySubscriber;
use Ineersa\CodingAgent\Session\CanonicalToolInvocationReader;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\SessionRunEventStore;
use Ineersa\CodingAgent\Tests\Support\ChildRunFixture;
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

    #[DataProvider('parentStates')]
    public function testChildLogIsReadOnceItsPendingTransitionIsRecovered(bool $parentSettled): void
    {
        /** @var DeferredSubagentBatchRepository $batchRepo */
        $batchRepo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        /** @var DeferredSubagentChildRepository $childRepo */
        $childRepo = self::getContainer()->get(DeferredSubagentChildRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $c = self::getContainer();
        $parent = $c->get(HatfieldSessionStore::class)->createSession('gap recovery');
        $tool = 'tool-batch-gap';
        ChildRunFixture::parentCall($c, $parent, $tool);
        $lifecycle = $factory->batchLifecycleId($parent, $tool);
        $c1 = $factory->childIdentity($parent, $tool);
        $batchRepo->reserveBatch(
            lifecycleId: $lifecycle,
            parentRunId: $parent,
            parentTurnNo: 1,
            parentToolCallId: $tool,
            parentOrderIndex: 0,
            deadlineAt: new \DateTimeImmutable('+600 seconds'),
            childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $c1['childRunId'], artifactId: $c1['artifactId'], agentName: 'g-one', task: 'G1', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $batchRepo->applyLaunchSuccessState($lifecycle, new \DateTimeImmutable());

        $child1Entity = $batchRepo->findByLifecycleId($lifecycle)?->child;
        $this->assertNotNull($child1Entity);
        $batchRepo->applyBatchChildLifecycleProjection(
            batchLifecycleId: $lifecycle,
            projection: new DeferredChildRunLifecycleProjectionDTO(RunStatus::Running, 1, 1, 'deepseek/deepseek-v4-flash', 'medium', inputTokens: 1),
            expectedChildProjectionVersion: $child1Entity->projectionVersion,
            expectedBatchProjectionVersion: $batchRepo->findByLifecycleId($lifecycle)->projectionVersion,
        );

        if ($parentSettled) {
            $batchRepo->claimInterruption($lifecycle, DeferredSubagentInterruptionKindEnum::ParentCancelled);
            $batchRepo->markTerminalCompletionEnqueued($lifecycle, new \DateTimeImmutable(), $batchRepo->findByLifecycleId($lifecycle)->projectionVersion, AgentArtifactStatusEnum::Cancelled);
        }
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

        $batchBeforeRecovery = $batchRepo->findByLifecycleId($lifecycle);
        $service = $c->get(DeferredSubagentBatchLifecycleService::class);
        if ($parentSettled) {
            try {
                $service->advance($lifecycle);
                $this->fail('A pending child transition cannot be treated as an empty tail.');
            } catch (\RuntimeException $error) {
                $this->assertStringContainsString('requires coordination recovery', $error->getMessage());
            }
            $this->assertSame(1, $batchRepo->findByLifecycleId($lifecycle)?->child->childEventCursor);
        }
        $startup = new PendingTransitionRecoverySubscriber($events, $c->get(PendingTransitionRecovery::class), $c->get(RunLockManager::class), $ownership, $parent, new TestLogger());
        $startup->onStarted(new WorkerStartedEvent(new Worker(['run_control' => new InMemoryTransport()], new TestMessageBus())));
        $this->assertSame(3, $events->latestSequenceFor($c1['childRunId']));
        $sql = self::getContainer()->get('test.sql_logger');
        $sql->records = [];
        $service->advance($lifecycle);
        $childReads = array_filter($sql->records, static fn (array $row): bool => str_starts_with($row['context']['sql'] ?? '', 'SELECT') && str_contains($row['context']['sql'], 'deferred_subagent_child'));
        $this->assertCount(2, $childReads, 'One fresh cursor read and one read of the stored result.');

        $child1Recovered = $batchRepo->findByLifecycleId($lifecycle)?->child;
        $this->assertSame($endSeq, $child1Recovered?->childEventCursor);
        $this->assertSame($reason, $child1Recovered?->childLifecycleProjection?->childStatus->value);
        $this->assertSame($reason, $child1Recovered?->terminalStatus);
        $this->assertNotNull($child1Recovered?->terminalCompletedAt);

        $batchAfterRecovery = $batchRepo->findByLifecycleId($lifecycle);
        $this->assertEquals($batchBeforeRecovery->terminalCompletionEnqueuedAt, $batchAfterRecovery->terminalCompletionEnqueuedAt);
        $this->assertSame($parentSettled, null !== $batchBeforeRecovery->terminalCompletionEnqueuedAt);

        $service->advance($lifecycle);
        $child1Dup = $batchRepo->findByLifecycleId($lifecycle)?->child;
        $this->assertSame($endSeq, $child1Dup?->childEventCursor);
    }

    public static function parentStates(): array
    {
        return ['open parent' => [false], 'parent cancellation already settled' => [true]];
    }

    public function testInterruptionClaimedWhileTheChildLogIsReadKeepsTheChildCursor(): void
    {
        $repo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $parent = self::getContainer()->get(HatfieldSessionStore::class)->createSession('header race');
        ChildRunFixture::parentCall(self::getContainer(), $parent, 'header-tool');
        $stale = $repo->reserveBatch('header-race', $parent, 1, 'header-tool', 0, new \DateTimeImmutable('+1 hour'),
            new DeferredSubagentBatchChildIntentDTO('header-child', 'header-artifact', 'worker', 'task', 'model', 'medium'));
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $repo->claimInterruption('header-race', DeferredSubagentInterruptionKindEnum::ParentCancelled);
        try {
            $repo->applyBatchChildLifecycleProjection('header-race', new DeferredChildRunLifecycleProjectionDTO(RunStatus::Completed, 1, 1, 'model', 'medium'), $stale->child()->projectionVersion, $stale->projectionVersion);
            $this->fail('A child tail read before the interruption was claimed must not be applied.');
        } catch (OptimisticLockException) {
        }
        self::getContainer()->get(DeferredSubagentBatchLifecycleService::class)->advance('header-race');
        $this->assertSame(DeferredSubagentInterruptionKindEnum::ParentCancelled, $repo->findByLifecycleId('header-race')->interruptionKind);
        $this->assertSame(0, (int) $em->getConnection()->fetchOne('SELECT child_event_cursor FROM deferred_subagent_child WHERE batch_lifecycle_id = ?', ['header-race']));
    }

    public function testWorkerStartWakesUnfinishedInvocationsNowAndAtTheirDeadline(): void
    {
        /** @var DeferredSubagentBatchRepository $batchRepo */
        $batchRepo = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $factory = new DeferredSubagentBatchIdentityFactory();
        $sessionId = self::getContainer()->get(HatfieldSessionStore::class)->createSession('batch worker recovery');
        $otherParent = 'parent-batch-other-'.bin2hex(random_bytes(2));
        $deadline = new \DateTimeImmutable('2026-01-01 00:05:00');

        $unfinishedTool = 'tool-unfinished';
        $unfinishedLifecycle = $factory->batchLifecycleId($sessionId, $unfinishedTool);
        $u1 = $factory->childIdentity($sessionId, $unfinishedTool);
        $batchRepo->reserveBatch(
            lifecycleId: $unfinishedLifecycle,
            parentRunId: $sessionId,
            parentTurnNo: 1,
            parentToolCallId: $unfinishedTool,
            parentOrderIndex: 0,
            deadlineAt: $deadline,
            childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $u1['childRunId'], artifactId: $u1['artifactId'], agentName: 'w-one', task: 'W1', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $batchRepo->applyLaunchSuccessState($unfinishedLifecycle, new \DateTimeImmutable());

        $reservedTool = 'tool-reserved';
        $reservedLifecycle = $factory->batchLifecycleId($sessionId, $reservedTool);
        $r1 = $factory->childIdentity($sessionId, $reservedTool);
        $batchRepo->reserveBatch(
            lifecycleId: $reservedLifecycle,
            parentRunId: $sessionId,
            parentTurnNo: 1,
            parentToolCallId: $reservedTool,
            parentOrderIndex: 1,
            deadlineAt: $deadline,
            childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $r1['childRunId'], artifactId: $r1['artifactId'], agentName: 'w-res', task: 'WR', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );

        $interruptTool = 'tool-interrupt';
        $interruptLifecycle = $factory->batchLifecycleId($sessionId, $interruptTool);
        $i1 = $factory->childIdentity($sessionId, $interruptTool);
        $batchRepo->reserveBatch(
            lifecycleId: $interruptLifecycle,
            parentRunId: $sessionId,
            parentTurnNo: 1,
            parentToolCallId: $interruptTool,
            parentOrderIndex: 2,
            deadlineAt: $deadline,
            childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $i1['childRunId'], artifactId: $i1['artifactId'], agentName: 'w-int', task: 'WI', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $batchRepo->applyLaunchSuccessState($interruptLifecycle, new \DateTimeImmutable());
        $batchRepo->claimInterruption($interruptLifecycle, DeferredSubagentInterruptionKindEnum::ParentCancelled);

        $otherTool = 'tool-other';
        $otherLifecycle = $factory->batchLifecycleId($otherParent, $otherTool);
        $o1 = $factory->childIdentity($otherParent, $otherTool);
        $batchRepo->reserveBatch(
            lifecycleId: $otherLifecycle,
            parentRunId: $otherParent,
            parentTurnNo: 1,
            parentToolCallId: $otherTool,
            parentOrderIndex: 0,
            deadlineAt: $deadline,
            childIntent: new DeferredSubagentBatchChildIntentDTO(childRunId: $o1['childRunId'], artifactId: $o1['artifactId'], agentName: 'w-oth', task: 'WO', launchModel: 'deepseek/deepseek-v4-flash', launchReasoning: 'medium'),
        );
        $batchRepo->applyLaunchSuccessState($otherLifecycle, new \DateTimeImmutable());

        $c = self::getContainer();
        ChildRunFixture::parentCall($c, $sessionId, 'another-call');
        $recoverySources = [$c->get(CanonicalToolInvocationReader::class), $c->get(ToolBatchStoreInterface::class), $c->get(DeferredToolCompletionRepositoryInterface::class), new TestLogger()];
        $wrongTransportBus = new TestMessageBus();
        $wrongTransportSubscriber = new DeferredSubagentBatchRunControlWorkerStartedSubscriber(
            $batchRepo,
            $wrongTransportBus,
            $sessionId,
            $this->lifecycleOn($wrongTransportBus, new MockClock(new \DateTimeImmutable('2026-01-01 00:00:00'))),
            ...$recoverySources,
        );
        $wrongWorker = new Worker(['tool' => new InMemoryTransport()], $wrongTransportBus);
        $wrongWorker->getMetadata()->set(['transportNames' => ['tool']]);
        $wrongTransportSubscriber(new WorkerStartedEvent($wrongWorker));
        $this->assertCount(0, $wrongTransportBus->messages);

        $unknownSessionBus = new TestMessageBus();
        $unknownSessionSubscriber = new DeferredSubagentBatchRunControlWorkerStartedSubscriber(
            $batchRepo,
            $unknownSessionBus,
            'unknown',
            $this->lifecycleOn($unknownSessionBus, new MockClock(new \DateTimeImmutable('2026-01-01 00:00:00'))),
            ...$recoverySources,
        );
        $unknownWorker = new Worker(['run_control' => new InMemoryTransport()], $unknownSessionBus);
        $unknownWorker->getMetadata()->set(['transportNames' => ['run_control']]);
        $unknownSessionSubscriber(new WorkerStartedEvent($unknownWorker));
        $this->assertCount(0, $unknownSessionBus->messages);

        $stampBus = new StampCapturingMessageBus();
        $clock = new MockClock(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $subscriber = new DeferredSubagentBatchRunControlWorkerStartedSubscriber(
            $batchRepo,
            $stampBus,
            $sessionId,
            $this->lifecycleOn($stampBus, $clock),
            ...$recoverySources,
        );
        $worker = new Worker(['run_control' => new InMemoryTransport()], $stampBus);
        $worker->getMetadata()->set(['transportNames' => ['run_control']]);
        $subscriber(new WorkerStartedEvent($worker));

        $delays = [];
        foreach ($stampBus->messages as $index => $message) {
            $this->assertInstanceOf(DeliverDeferredSubagentBatchLifecycleMessage::class, $message);
            $delays[$message->batchLifecycleId][] = $this->extractDelayMs($stampBus->stampsByIndex[$index]);
        }
        ksort($delays);
        $expected = array_fill_keys([$unfinishedLifecycle, $reservedLifecycle, $interruptLifecycle], [0, 300_000]);
        ksort($expected);
        $this->assertSame($expected, $delays, 'Each unfinished invocation of this session is woken now and at its deadline.');
    }

    protected static function createKernel(array $options = []): Kernel
    {
        return new SqlLoggingKernel('test', false);
    }

    private function lifecycleOn(MessageBusInterface $bus, ClockInterface $clock): DeferredSubagentBatchLifecycleService
    {
        $c = self::getContainer();

        return new DeferredSubagentBatchLifecycleService(
            $c->get(DeferredSubagentBatchRepository::class), $c->get(SessionRunEventStore::class), $c->get(DeferredChildRunEventProjector::class),
            $this->createStub(AgentRunnerInterface::class), $c->get(DeferredToolCompletionRepositoryInterface::class), $c->get(DeferredSubagentBatchProgressDeliveryService::class),
            $c->get(DeferredSubagentBatchCompletionService::class), $c->get(CanonicalToolInvocationReader::class), $bus, $clock, new TestLogger(),
        );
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
