<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\CoordinationActionValidator;
use Ineersa\AgentCore\Application\Handler\HookDispatcher;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\StepDispatcher;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStep;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\CanonicalStartRecordTestBinder;
use Ineersa\AgentCore\Tests\Support\TestActiveRunContext;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestTransitionFinalizerFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/** Regression: commits log one canonical-event summary, not one line per event. */
final class RunCommitLoggingTest extends TestCase
{
    public function testCommitLogsSummaryOnlyAfterRememberingPersistedState(): void
    {
        $logger = new TestLogger();
        $activeRunContext = new TestActiveRunContext();
        $previous = RunState::queued('run-1');
        $activeRunContext->loadRecovered($previous);
        $eventStore = new RecordingEventStore();

        $commit = new RunCommit(
            activeRunContext: $activeRunContext,
            eventStore: $eventStore,
            logger: $logger,
            finalizer: TestTransitionFinalizerFactory::create($eventStore, new StepDispatcher(new TestMessageBus(), new TestMessageBus(), new TestLogger(), events: new EventDispatcher())),
            hookDispatcher: new HookDispatcher([]),
            tracer: new RunTracer(new NullLogger()),
            actionValidator: new CoordinationActionValidator(),
        );

        $next = new RunState(
            runId: 'run-1',
            status: RunStatus::Running,
            version: $previous->version + 1,
            turnNo: 1,
            lastSeq: 0,
            model: 'test-model',
        );
        $events = [
            new RunEvent('run-1', 0, 1, 'user.message', ['text' => 'hi']),
            new RunEvent('run-1', 0, 1, 'assistant.message', ['text' => 'ok']),
        ];

        $commit->commit($previous, $next, $events);

        $this->assertSame(1, $eventStore->appendManyCalls);
        $this->assertCount(2, $eventStore->appended);
        $this->assertSame(2, $activeRunContext->requireLoaded('run-1')->lastSeq);
        $this->assertSame($next->version + 1, $activeRunContext->requireLoaded('run-1')->version);

        $messages = array_column($logger->records, 'message');
        $this->assertContains('persistence.events_committed', $messages);
        $this->assertNotContains('event_store.appended', $messages);
    }

    public function testNoEventCommitStillRemembersHandlerStateWithoutDiagnosticBump(): void
    {
        $activeRunContext = new TestActiveRunContext();
        $previous = RunState::queued('run-1');
        $activeRunContext->loadRecovered($previous);
        $next = $previous->with(['status' => RunStatus::Running, 'version' => $previous->version + 1]);

        (new RunCommit(
            activeRunContext: $activeRunContext,
            eventStore: new RecordingEventStore(),
            logger: new TestLogger(),
            finalizer: TestTransitionFinalizerFactory::create(new RecordingEventStore(), new StepDispatcher(new TestMessageBus(), new TestMessageBus(), new TestLogger(), events: new EventDispatcher())),
            hookDispatcher: new HookDispatcher([]),
            tracer: new RunTracer(new NullLogger()),
            actionValidator: new CoordinationActionValidator(),
        ))->commit($previous, $next, []);

        $this->assertSame($next, $activeRunContext->requireLoaded('run-1'));
    }

    /**
     * Hot delivery sends the work decoded from the journal, which is what
     * PendingTransitionRecovery sends, with effect order and envelope stamps.
     */
    public function testHotDispatchSendsTheVerifiedJournalWorkLikeRecovery(): void
    {
        $active = new TestActiveRunContext();
        $previous = RunState::queued('run-1');
        $active->loadRecovered($previous);
        $store = new RecordingEventStore();
        $store->decodeWork = true;
        $commandBus = new TestMessageBus();
        $executionBus = new TestMessageBus();
        $commit = new RunCommit(
            activeRunContext: $active,
            eventStore: $store,
            logger: new TestLogger(),
            finalizer: TestTransitionFinalizerFactory::create($store, new StepDispatcher($commandBus, $executionBus, new TestLogger(), events: new EventDispatcher())),
            hookDispatcher: new HookDispatcher([]),
            tracer: new RunTracer(new NullLogger()),
            actionValidator: new CoordinationActionValidator(),
        );
        $first = new ExecuteLlmStep('run-1', 1, 'step-1', 1, 'key-1', 'tools', [new AgentMessage('user', [['type' => 'text', 'text' => 'hi']])]);
        $delayed = new Envelope(new ExecuteLlmStep('run-1', 1, 'step-2', 1, 'key-2', 'tools'), [new DelayStamp(5)]);
        $advance = new AdvanceRun('run-1', 1, 'advance', 1, 'advance-key');

        $commit->commit($previous, $previous->with(['status' => RunStatus::Running]), [new RunEvent('run-1', 0, 1, 'turn_advanced', ['turn_no' => 1])], [$first, $delayed], postCommitEffects: [$advance]);

        $journaled = $store->journaledWork['run-1'];
        $this->assertSame($journaled['effects'], $executionBus->messages);
        $this->assertSame($journaled['post_commit_effects'], $commandBus->messages);
        $this->assertNotSame($first, $executionBus->messages[0]);
        $this->assertEquals($first, $executionBus->messages[0]);
        $this->assertInstanceOf(Envelope::class, $executionBus->messages[1]);
        $this->assertEquals([new DelayStamp(5)], $executionBus->messages[1]->all(DelayStamp::class));
        $this->assertEquals($advance, $commandBus->messages[0]);
    }

    public function testNoEventCommitCannotBypassPendingTransition(): void
    {
        $active = new TestActiveRunContext();
        $previous = RunState::queued('run-1');
        $active->loadRecovered($previous);
        $store = $this->createMock(PreparedTransitionEventStoreInterface::class);
        $store->expects($this->once())->method('assertTransitionReady')->with('run-1')
            ->willThrowException(new \RuntimeException('coordination pending'));
        $store->expects($this->never())->method('appendTransition');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');
        $commit = new RunCommit(
            activeRunContext: $active,
            eventStore: $store,
            logger: new TestLogger(),
            finalizer: TestTransitionFinalizerFactory::create($store, new StepDispatcher($bus, $bus, new TestLogger(), events: new EventDispatcher())),
            hookDispatcher: new HookDispatcher([]),
            tracer: new RunTracer(new NullLogger()),
            actionValidator: new CoordinationActionValidator(),
        );

        try {
            $commit->commit($previous, $previous->with(['status' => RunStatus::Running]), [], [new \stdClass()]);
            $this->fail('Pending coordination must block even an event-free commit.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('coordination pending', $exception->getMessage());
        }
        $this->assertSame($previous, $active->requireLoaded('run-1'));
    }
}

final class RecordingEventStore implements PreparedTransitionEventStoreInterface
{
    public bool $failAppend = false;

    /** Keep work as the journal returns it: decoded, not the caller's objects. */
    public bool $decodeWork = false;

    /** @var array<string, array<string, mixed>> */
    public array $journaledWork = [];

    public int $appendManyCalls = 0;

    /** @var list<RunEvent> */
    public array $appended = [];

    /** @var array<string, VerifiedTransitionDTO> */
    private array $pending = [];

    public function appendTransition(array $events, array $work): array
    {
        $runId = $events[0]->runId ?? $work['run_id'] ?? null;
        if (!\is_string($runId) || '' === $runId) {
            throw new \InvalidArgumentException('Prepared transition requires run identity.');
        }
        $this->assertTransitionReady($runId);

        ++$this->appendManyCalls;
        $out = [];
        foreach ($events as $event) {
            if ($this->failAppend) {
                throw new \RuntimeException('append failed');
            }
            $persisted = new RunEvent($event->runId, \count($this->appended) + 1, $event->turnNo, $event->type, $event->payload, $event->createdAt);
            $this->appended[] = $persisted;
            $out[] = $persisted;
        }
        $work = CanonicalStartRecordTestBinder::bind($work, $out);
        if ($this->decodeWork) {
            $work = unserialize(serialize($work));
            $this->journaledWork[$runId] = $work;
        }
        $this->pending[$runId] = new VerifiedTransitionDTO(
            hash('sha256', serialize([$work, $out])),
            $work,
            array_map(static fn (RunEvent $event): int => $event->seq, $out),
        );

        return $out;
    }

    public function assertTransitionReady(string $runId): void
    {
    }

    public function verifiedPendingTransition(string $runId): ?VerifiedTransitionDTO
    {
        return $this->pending[$runId] ?? null;
    }

    public function verifiedPendingBatch(string $runId, VerifiedTransitionDTO $verified): array
    {
        $pending = $this->verifiedPendingTransition($runId);
        if (null === $pending || $pending->identity !== $verified->identity) {
            throw new \RuntimeException('Fixture transition identity mismatch.');
        }

        return [];
    }

    public function finalizeVerifiedTransition(string $runId, VerifiedTransitionDTO $verified): void
    {
        if (($this->pending[$runId]->identity ?? null) !== $verified->identity) {
            throw new \RuntimeException('Fixture transition identity mismatch.');
        }
        unset($this->pending[$runId]);
    }

    public function assertVerifiedTransition(string $runId, VerifiedTransitionDTO $verified): void
    {
        if (($this->pending[$runId]->identity ?? null) !== $verified->identity) {
            throw new \RuntimeException('Fixture transition identity changed.');
        }
    }

    public function latestSequenceFor(string $runId): ?int
    {
        $events = $this->allFor($runId);

        return [] === $events ? null : $events[array_key_last($events)]->seq;
    }

    public function firstFor(string $runId): ?RunEvent
    {
        return $this->allFor($runId)[0] ?? null;
    }

    public function rangeFor(string $runId, int $startSeq, int $endSeq): iterable
    {
        foreach ($this->allFor($runId) as $event) {
            if ($event->seq >= $startSeq && $event->seq <= $endSeq) {
                yield $event;
            }
        }
    }

    public function reverseFor(string $runId): iterable
    {
        return array_reverse($this->allFor($runId));
    }

    public function allFor(string $runId): array
    {
        return array_values(array_filter($this->appended, static fn (RunEvent $event): bool => $event->runId === $runId));
    }
}
