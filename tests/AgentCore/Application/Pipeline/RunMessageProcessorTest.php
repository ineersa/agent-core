<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Pipeline;

use Ineersa\AgentCore\Application\Handler\CoordinationActionValidator;
use Ineersa\AgentCore\Application\Handler\HookDispatcher;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\RunTracer;
use Ineersa\AgentCore\Application\Handler\StepDispatcher;
use Ineersa\AgentCore\Application\Pipeline\HandlerResult;
use Ineersa\AgentCore\Application\Pipeline\RunCommit;
use Ineersa\AgentCore\Application\Pipeline\RunMessageHandler;
use Ineersa\AgentCore\Application\Pipeline\RunMessageProcessor;
use Ineersa\AgentCore\Contract\Exception\RunContextNotLoadedException;
use Ineersa\AgentCore\Contract\History\HistoryTailDiscardInterface;
use Ineersa\AgentCore\Contract\PreparedTransitionEventStoreInterface;
use Ineersa\AgentCore\Domain\Command\PendingCommand;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\InMemoryCommandStore;
use Ineersa\AgentCore\Tests\Support\TestActiveRunContext;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\AgentCore\Tests\Support\TestTransitionFinalizerFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class RunMessageProcessorTest extends TestCase
{
    public function testDiscardPublishesBeforeResetAndNoOpHandler(): void
    {
        $this->exerciseDiscard(false);
    }

    public function testFailedDiscardAppendCannotResetMetadataOrRunHandler(): void
    {
        $this->exerciseDiscard(true);
    }

    public function testPendingDuplicateStopsBeforeHistoryMutationButCompletedIdentityCanRunAgain(): void
    {
        $active = new TestActiveRunContext();
        $active->loadRecovered(RunState::queued('run'));
        $store = $this->createMock(PreparedTransitionEventStoreInterface::class);
        $store->expects($this->never())->method('appendTransition');
        $commands = new InMemoryCommandStore();
        $commands->enqueue(new PendingCommand('run', 'follow_up', 'same'));
        $discard = $this->createMock(HistoryTailDiscardInterface::class);
        $discard->expects($this->once())->method('isContextMutatingMessage')->willReturn(false);
        $discard->expects($this->never())->method('prepareForwardTailDiscard');
        $handler = $this->createMock(RunMessageHandler::class);
        $handler->method('supports')->willReturn(true);
        $handler->expects($this->once())->method('handle')->willReturn(new HandlerResult());
        $dispatcher = new StepDispatcher(new TestMessageBus(), new TestMessageBus(), new TestLogger(), events: new EventDispatcher());
        $commit = new RunCommit(
            activeRunContext: $active,
            eventStore: $store,
            logger: new NullLogger(),
            finalizer: TestTransitionFinalizerFactory::create($store, $dispatcher, commands: $commands),
            hookDispatcher: new HookDispatcher([]),
            tracer: new RunTracer(new NullLogger()),
            actionValidator: new CoordinationActionValidator(),
        );
        $processor = new RunMessageProcessor($active, new RunLockManager(new LockFactory(new InMemoryStore())), $commit, [$handler], $commands, $discard);
        $message = new ApplyCommand('run', 0, 'step', 1, 'same', 'follow_up', []);
        $processor->process('test', $message);
        $commands->markApplied('run', 'same');
        $processor->process('test', $message);
    }

    public function testNoOpHandlerReleasesRecoveredTerminalChild(): void
    {
        $active = new TestActiveRunContext();
        $child = new RunState(
            runId: 'child-run',
            status: RunStatus::Completed,
            turnNo: 1,
            lastSeq: 4,
            model: 'test-model',
            parentRunId: 'parent-run',
        );
        $active->loadRecovered($child);
        $handler = $this->createMock(RunMessageHandler::class);
        $handler->method('supports')->willReturn(true);
        $handler->expects($this->once())->method('handle')->willReturn(new HandlerResult());
        $store = $this->createMock(PreparedTransitionEventStoreInterface::class);
        $store->expects($this->never())->method('appendTransition');
        $dispatcher = new StepDispatcher(new TestMessageBus(), new TestMessageBus(), new TestLogger(), events: new EventDispatcher());
        $commit = new RunCommit(
            activeRunContext: $active,
            eventStore: $store,
            logger: new NullLogger(),
            finalizer: TestTransitionFinalizerFactory::create($store, $dispatcher),
            hookDispatcher: new HookDispatcher([]),
            tracer: new RunTracer(new NullLogger()),
            actionValidator: new CoordinationActionValidator(),
        );
        $processor = new RunMessageProcessor($active, new RunLockManager(new LockFactory(new InMemoryStore())), $commit, [$handler], new InMemoryCommandStore(), historyTailDiscard: $this->createStub(HistoryTailDiscardInterface::class));

        $processor->process('test', new AdvanceRun('child-run', 1, 'step', 1, 'identity'));

        $this->expectException(RunContextNotLoadedException::class);
        $active->requireLoaded('child-run');
    }

    public function testNoOpHandlerKeepsActiveChildAndParentLoaded(): void
    {
        $active = new TestActiveRunContext();
        $active->loadRecovered(new RunState(
            runId: 'child-run',
            status: RunStatus::WaitingHuman,
            turnNo: 1,
            lastSeq: 3,
            model: 'test-model',
            parentRunId: 'parent-run',
        ));
        $active->loadRecovered(new RunState(
            runId: 'parent-run',
            status: RunStatus::Completed,
            turnNo: 2,
            lastSeq: 8,
            model: 'test-model',
        ));
        $handler = $this->createMock(RunMessageHandler::class);
        $handler->expects($this->exactly(2))->method('supports')->willReturn(true);
        $handler->expects($this->exactly(2))->method('handle')->willReturn(new HandlerResult());
        $store = $this->createMock(PreparedTransitionEventStoreInterface::class);
        $store->expects($this->never())->method('appendTransition');
        $dispatcher = new StepDispatcher(new TestMessageBus(), new TestMessageBus(), new TestLogger(), events: new EventDispatcher());
        $commit = new RunCommit(
            activeRunContext: $active,
            eventStore: $store,
            logger: new NullLogger(),
            finalizer: TestTransitionFinalizerFactory::create($store, $dispatcher),
            hookDispatcher: new HookDispatcher([]),
            tracer: new RunTracer(new NullLogger()),
            actionValidator: new CoordinationActionValidator(),
        );
        $processor = new RunMessageProcessor($active, new RunLockManager(new LockFactory(new InMemoryStore())), $commit, [$handler], new InMemoryCommandStore(), historyTailDiscard: $this->createStub(HistoryTailDiscardInterface::class));

        $processor->process('test', new AdvanceRun('child-run', 1, 'step', 1, 'child-identity'));
        $processor->process('test', new AdvanceRun('parent-run', 2, 'step', 1, 'parent-identity'));

        $this->assertSame(RunStatus::WaitingHuman, $active->requireLoaded('child-run')->status);
        $this->assertSame(RunStatus::Completed, $active->requireLoaded('parent-run')->status);
    }

    private function exerciseDiscard(bool $failAppend): void
    {
        $active = new TestActiveRunContext();
        $active->loadRecovered(RunState::queued('run'));
        $store = $this->createMock(PreparedTransitionEventStoreInterface::class);
        $store->expects($this->once())->method('appendTransition')->willReturnCallback(static function (array $events) use ($failAppend): array {
            $event = $events[0];
            if ($failAppend) {
                throw new \RuntimeException('append failed');
            }

            return [new RunEvent($event->runId, 7, $event->turnNo, $event->type, $event->payload)];
        });
        $pending = new VerifiedTransitionDTO('discard', 'run', [7]);
        $store->expects($failAppend ? $this->never() : $this->once())->method('verifiedPendingTransition')->with('run')->willReturn($pending);
        $store->expects($failAppend ? $this->never() : $this->once())->method('finalizeVerifiedTransition')->with('run', $pending, true);
        $discard = $this->createMock(HistoryTailDiscardInterface::class);
        $discard->method('isContextMutatingMessage')->willReturn(true);
        $discard->expects($this->once())->method('prepareForwardTailDiscard')->willReturn(RunEvent::forAppend('run', 0, 'history_tail_discarded', ['after_turn_no' => 0]));
        $discard->expects($failAppend ? $this->never() : $this->once())->method('afterDiscardCommitted')->willReturnCallback(function () use ($active): void {
            $this->assertSame(7, $active->requireLoaded('run')->lastSeq);
            $this->assertSame(1, $active->requireLoaded('run')->version);
        });
        $handler = $this->createMock(RunMessageHandler::class);
        $handler->method('supports')->willReturn(true);
        $handler->expects($failAppend ? $this->never() : $this->once())->method('handle')->willReturnCallback(function (object $message, RunState $state): HandlerResult {
            $this->assertSame(7, $state->lastSeq);

            return new HandlerResult();
        });
        $bus = new TestMessageBus();
        $dispatcher = new StepDispatcher($bus, $bus, new TestLogger(), events: new EventDispatcher());
        $commit = new RunCommit(
            activeRunContext: $active,
            eventStore: $store,
            logger: new NullLogger(),
            finalizer: TestTransitionFinalizerFactory::create($store, $dispatcher),
            hookDispatcher: new HookDispatcher([]),
            tracer: new RunTracer(new NullLogger()),
            actionValidator: new CoordinationActionValidator(),
        );
        $processor = new RunMessageProcessor($active, new RunLockManager(new LockFactory(new InMemoryStore())), $commit, [$handler], new InMemoryCommandStore(), $discard);
        if ($failAppend) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('append failed');
        }
        $processor->process('test', new AdvanceRun('run', 0, 'step', 1, 'identity'));
        $this->assertSame(7, $active->requireLoaded('run')->lastSeq);
    }
}
