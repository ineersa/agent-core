<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Application\Pipeline;

use Ineersa\AgentCore\Application\DTO\RunStateReplayResult;
use Ineersa\AgentCore\Application\Handler\CoordinationActionValidator;
use Ineersa\AgentCore\Application\Handler\HookDispatcher;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\StepDispatcher;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Contract\ApplicationDbTransactionInterface;
use Ineersa\AgentCore\Contract\History\HistorySelectionServiceInterface;
use Ineersa\AgentCore\Contract\Replay\RunStateRebuilderInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Event\RunEventTypeEnum;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\TestActiveRunContext;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestTransitionFinalizerFactory;
use Ineersa\CodingAgent\Application\Message\RepairSession;
use Ineersa\CodingAgent\Application\Message\SelectHistoryEntry;
use Ineersa\CodingAgent\Application\Pipeline\SessionMaintenanceHandler;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Runtime\Contract\RepairResult;
use Ineersa\CodingAgent\Runtime\Contract\SessionRepairRefusalReasonEnum;
use Ineersa\CodingAgent\Runtime\Messenger\OwnerRunInitializationMiddleware;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapProducer;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\History\HistorySelectionService;
use Ineersa\CodingAgent\Session\Repair\SessionRepairServiceInterface;
use Ineersa\CodingAgent\Session\RunHistoryIndex;
use Ineersa\CodingAgent\Tests\Support\HistoryEventStoreFactory;
use Ineersa\CodingAgent\Tests\Support\RecordingRuntimeEventSink;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

/**
 * Thesis: a history selection emits the transient position event the runtime
 * protocol needs, in addition to persisting canonical selection.
 * RuntimeEventMapper intentionally drops history_position_set, so without this
 * bridge the transcript cannot rebuild at the selected retained boundary.
 */
#[CoversNothing]
final class SessionMaintenanceHandlerTest extends IsolatedKernelTestCase
{
    private const string RUN_ID = 'test-history-select-run';

    #[Test]
    public function selectHistoryEntryPersistsSelectionAndEmitsOneRuntimePositionEvent(): void
    {
        $eventStore = HistoryEventStoreFactory::create(self::getContainer()->get(HatfieldSessionStore::class), $this->sessionEvents());

        $activeRunContext = new TestActiveRunContext();
        $activeRunContext->loadRecovered(new RunState(
            runId: self::RUN_ID,
            status: RunStatus::Running,
            turnNo: 1,
            lastSeq: 3,
            model: 'test-model',
        ));
        $rebuiltState = new RunState(
            runId: self::RUN_ID,
            status: RunStatus::Running,
            turnNo: 0,
            lastSeq: 4,
            model: 'test-model',
        );
        $rebuilder = $this->createMock(RunStateRebuilderInterface::class);
        $rebuilder->expects($this->once())
            ->method('rebuildAtPosition')
            ->with($this->isInstanceOf(RunState::class), self::RUN_ID, 0)
            ->willReturn(RunStateReplayResult::rebuilt($rebuiltState));

        $historySelectionService = new HistorySelectionService(
            eventStore: $eventStore,
            runStateRebuilder: $rebuilder,
            activeRunContext: $activeRunContext,
            lockManager: new RunLockManager(new LockFactory(new InMemoryStore())),
            logger: new NullLogger(),
            historyIndex: self::getContainer()->get(RunHistoryIndex::class),
            runCommit: new RunCommit(
                activeRunContext: $activeRunContext,
                eventStore: $eventStore,
                logger: new NullLogger(),
                finalizer: TestTransitionFinalizerFactory::create($eventStore, new StepDispatcher(new TestMessageBus(), new TestMessageBus(), new TestLogger(), events: new EventDispatcher())),
                hookDispatcher: new HookDispatcher([]),
                tracer: new RunTracer(new NullLogger()),
                actionValidator: new CoordinationActionValidator(),
            ),
        );
        $sink = new RecordingRuntimeEventSink();

        $this->bus($historySelectionService, $sink, $activeRunContext)->dispatch(new SelectHistoryEntry(self::RUN_ID, 1, Uuid::v4()->toRfc4122(), 'user'));

        $canonical = $eventStore->allFor(self::RUN_ID);
        $this->assertCount(4, $canonical);
        $this->assertSame(RunEventTypeEnum::HistoryPositionSet->value, $canonical[3]->type);
        $this->assertSame(0, $canonical[3]->payload['position_turn_no']);
        $this->assertSame(1, $canonical[3]->payload['selected_prompt_turn_no']);

        /** @var list<RuntimeEvent> $events */
        $events = iterator_to_array($sink->drain(self::RUN_ID));
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertSame(RuntimeEventTypeEnum::RunHistoryPositionChanged->value, $event->type);
        $this->assertSame(self::RUN_ID, $event->runId);
        $this->assertSame(0, $event->payload['position_turn_no'] ?? null);
        $this->assertSame(1, $event->payload['selected_prompt_turn_no'] ?? null);
        $this->assertSame(4, $event->seq);
    }

    public function testSynchronousRepairReturnsHandledResultAndEmitsRefusalWithoutExceptionDetails(): void
    {
        $repair = $this->createMock(SessionRepairServiceInterface::class);
        $result = new RepairResult(true, false, 'refused', SessionRepairRefusalReasonEnum::AmbiguousPendingWork);
        $repair->expects($this->once())->method('repair')->with(self::RUN_ID, false)->willReturn($result);
        $sink = new RecordingRuntimeEventSink();
        $registry = new TestActiveRunContext();
        $registry->loadRecovered(new RunState(self::RUN_ID, RunStatus::Running));
        $bus = $this->bus($this->createStub(HistorySelectionServiceInterface::class), $sink, $registry, $repair);
        $this->assertSame($result, $this->repair($bus, false));
        $events = iterator_to_array($sink->drain(self::RUN_ID));
        $this->assertCount(1, $events);
        $this->assertSame('session.repair.completed', $events[0]->type);
        $this->assertSame('completed', $events[0]->payload['status']);
        $this->assertSame('ambiguous_pending_work', $events[0]->payload['refusal_reason']);
        $this->assertArrayNotHasKey('exception_class', $events[0]->payload);
        $this->assertArrayNotHasKey('exception_message', $events[0]->payload);
    }

    public function testOwnerRepairFailureEmitsSanitizedReplyAndPropagatesToSynchronousCaller(): void
    {
        $repair = $this->createMock(SessionRepairServiceInterface::class);
        $repair->expects($this->once())->method('repair')->willThrowException(new \RuntimeException('private detail'));
        $sink = new RecordingRuntimeEventSink();
        $registry = new TestActiveRunContext();
        $registry->loadRecovered(new RunState(self::RUN_ID, RunStatus::Running));
        $bus = $this->bus($this->createStub(HistorySelectionServiceInterface::class), $sink, $registry, $repair);
        try {
            $this->repair($bus, true);
            $this->fail('Owner repair failure must propagate.');
        } catch (HandlerFailedException $exception) {
            $this->assertSame('private detail', $exception->getPrevious()->getMessage());
        }
        $events = iterator_to_array($sink->drain(self::RUN_ID));
        $this->assertCount(1, $events);
        $this->assertSame('failed', $events[0]->payload['status']);
        $this->assertSame(\RuntimeException::class, $events[0]->payload['exception_class']);
        $this->assertArrayNotHasKey('exception_message', $events[0]->payload);
        $this->assertNotEmpty($events[0]->payload['commandId']);
    }

    public function testFailedSelectionReportsItsReason(): void
    {
        $selection = $this->createStub(HistorySelectionServiceInterface::class);
        $selection->method('selectEntry')->willThrowException(new \RuntimeException('Turn 1 does not exist.'));
        $sink = new RecordingRuntimeEventSink();
        $registry = new TestActiveRunContext();
        $registry->loadRecovered(new RunState(self::RUN_ID, RunStatus::Running));

        $this->bus($selection, $sink, $registry)->dispatch(new SelectHistoryEntry(self::RUN_ID, 1, Uuid::v4()->toRfc4122(), 'user'));

        $events = iterator_to_array($sink->drain(self::RUN_ID));
        $this->assertCount(1, $events);
        $this->assertSame('History select failed. Turn 1 does not exist.', $events[0]->payload['error']);
    }

    /** @return list<RunEvent> */
    private function sessionEvents(): array
    {
        return [
            new RunEvent(self::RUN_ID, 1, 0, RunEventTypeEnum::RunStarted->value, [
                'payload' => ['messages' => [[
                    'role' => 'user',
                    'content' => [['type' => 'text', 'text' => 'First prompt']],
                ]]],
            ]),
            new RunEvent(self::RUN_ID, 2, 1, RunEventTypeEnum::TurnAdvanced->value, [
                'turn_no' => 1,
                'step_id' => 'follow_up-1',
            ]),
            new RunEvent(self::RUN_ID, 3, 1, RunEventTypeEnum::HistoryPositionSet->value, [
                'position_turn_no' => 1,
                'previous_position_turn_no' => 0,
                'reason' => 'continue',
            ]),
        ];
    }

    /** As the controller's RepairHandler does, then reads the result of the synchronous owner handler. */
    private function repair(MessageBus $bus, bool $apply): ?RepairResult
    {
        $envelope = $bus->dispatch(new RepairSession(self::RUN_ID, $apply, Uuid::v4()->toRfc4122(), self::getContainer()->get(ApplicationDbTransactionInterface::class)->committedTransition(self::RUN_ID)));

        return $envelope->last(HandledStamp::class)?->getResult();
    }

    private function bus(
        HistorySelectionServiceInterface $historySelectionService,
        RecordingRuntimeEventSink $sink,
        TestActiveRunContext $activeRunContext,
        ?SessionRepairServiceInterface $repair = null,
    ): MessageBus {
        $container = self::getContainer();

        $handler = new SessionMaintenanceHandler($historySelectionService, $repair ?? $this->createStub(SessionRepairServiceInterface::class), $sink, true, new NullLogger(), $activeRunContext, $container->get(RunMessageProcessor::class), $container->get(OwnerRunInitializationMiddleware::class), $container->get(PendingTransitionRecovery::class), $container->get(DeferredSubagentBatchRepository::class), $container->get(SessionBootstrapProducer::class), $container->get(RunLockManager::class), $container->get(ApplicationDbTransactionInterface::class), $container->get(ClockInterface::class));

        return new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            SelectHistoryEntry::class => [[$handler, 'select']],
            RepairSession::class => [[$handler, 'repair']],
        ]))]);
    }
}
