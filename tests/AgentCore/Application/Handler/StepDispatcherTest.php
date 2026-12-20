<?php

declare(strict_types=1);

namespace Ineersa\AgentCore\Tests\Application\Handler;

use Ineersa\AgentCore\Application\Handler\EffectDispatchFailedEvent;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Handler\StepDispatcher;
use Ineersa\AgentCore\Domain\Coordination\DTO\VerifiedTransitionDTO;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\CompactRun;
use Ineersa\AgentCore\Domain\Message\ExecuteLlmStepReference;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

final class StepDispatcherTest extends TestCase
{
    public function testCoordinationReceivesTheSameVerifiedDtoThroughMessenger(): void
    {
        $verified = new VerifiedTransitionDTO('identity', ['run_id' => 'run-1']);
        $action = new AdvanceRun('run-1', 1, 'advance-1', 1, 'advance-key');
        $received = [];
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            AdvanceRun::class => [static function (AdvanceRun $message, VerifiedTransitionDTO $evidence) use (&$received): void {
                $received[] = [$message, $evidence];
            }],
        ]))]);
        $dispatcher = new StepDispatcher($bus, $bus, new TestLogger(), new EventDispatcher());
        $dispatcher->dispatchCoordinationActions([$action], $verified);
        $this->assertSame([[$action, $verified]], $received);
    }

    public function testDispatchesCoordinationActionsOnCommandBusInOrder(): void
    {
        $commandBus = new TestMessageBus();
        $dispatcher = new StepDispatcher($commandBus, $commandBus, new TestLogger(), events: new EventDispatcher());

        $advance = new AdvanceRun('run-1', 1, 'advance-1', 1, 'advance-key');
        $compact = new CompactRun('run-1', 1, 'compact-1', 1, 'compact-key');

        $dispatcher->dispatchCoordinationActions([$advance, $compact], null);

        $this->assertSame([$advance, $compact], $commandBus->messages);
    }

    public function testPartialRejectionIsReportedAfterLockReleaseWithoutStoppingOtherSends(): void
    {
        $factory = new LockFactory(new InMemoryStore());
        $locks = new RunLockManager($factory);
        $events = new EventDispatcher();
        $outcomes = [];
        $events->addListener(EffectDispatchFailedEvent::class, static function (EffectDispatchFailedEvent $event) use (&$outcomes): void {
            $outcomes[] = $event;
        });
        $first = new AdvanceRun('run-1', 1, 'first', 1, 'first');
        $second = new CompactRun('run-1', 1, 'second', 1, 'second');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->exactly(2))->method('dispatch')->willReturnCallback(function (object $message) use ($factory, $first): Envelope {
            $probe = $factory->createLock('agent_loop.run.run-1');
            $this->assertTrue($probe->acquire(), 'Messenger must not run under the owner lock.');
            $probe->release();
            if ($message === $first) {
                throw new \RuntimeException('sensitive transport detail');
            }

            return new Envelope($message);
        });
        $logger = new TestLogger();
        $dispatcher = new StepDispatcher($bus, $bus, $logger, $events);
        $locks->synchronized('run-1', function () use ($locks, $dispatcher, $first, $second, &$outcomes): void {
            $locks->afterRelease('run-1', static fn () => $dispatcher->dispatchEffects([$first, $second]));
            $this->assertSame([], $outcomes);
        });
        $this->assertCount(1, $outcomes);
        $this->assertSame('run-1', $outcomes[0]->runId);
        $this->assertSame(1, $outcomes[0]->accepted);
        $this->assertSame(1, $outcomes[0]->failed);
        $this->assertStringNotContainsString('sensitive transport detail', json_encode($logger->records, \JSON_THROW_ON_ERROR));
    }

    public function testUnboundStartRecordEffectSendsNothing(): void
    {
        $commandBus = new TestMessageBus();
        $executionBus = new TestMessageBus();
        $logger = new TestLogger();
        $events = new EventDispatcher();
        $outcomes = [];
        $events->addListener(EffectDispatchFailedEvent::class, static function (EffectDispatchFailedEvent $event) use (&$outcomes): void {
            $outcomes[] = [$event->runId, $event->accepted, $event->failed];
        });
        $dispatcher = new StepDispatcher($commandBus, $executionBus, $logger, $events);
        $unbound = new ExecuteLlmStepReference('run-1', 2, 'step-2', 1, 'key-2', 'tools-2', 1, 'abc');

        try {
            $dispatcher->dispatchEffects([new AdvanceRun('run-1', 1, 'advance-1', 1, 'advance-key'), new Envelope($unbound)]);
            $this->fail('An unbound reference must not be sent.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Refusing to send an effect that is not bound to its canonical start record.', $exception->getMessage());
        }
        $this->assertSame([], $commandBus->messages, 'Effects before the unbound one are not sent either.');
        $this->assertSame([], $executionBus->messages);
        $this->assertSame([['run-1', 0, 2]], $outcomes, 'The user learns that neither request was sent.');
        $this->assertSame(['runtime.effects_refused'], array_column($logger->records, 'message'));
        $this->assertSame([ExecuteLlmStepReference::class, 'Refusing to send an effect that is not bound to its canonical start record.'], [$logger->records[0]['context']['message_type'], $logger->records[0]['context']['error_message']]);

        $bound = $unbound->bindCanonicalStartRecord(5, 1024);
        $dispatcher->dispatchEffects([$bound]);
        $this->assertSame([$bound], $executionBus->messages);
        $this->assertCount(1, $outcomes);
    }
}
