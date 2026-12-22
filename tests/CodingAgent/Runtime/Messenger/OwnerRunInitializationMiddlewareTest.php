<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Messenger;

use Ineersa\AgentCore\Application\DTO\RunStateReplayResult;
use Ineersa\AgentCore\Application\Handler\RunLockManager;
use Ineersa\AgentCore\Application\Pipeline\AdvanceRunHandler;
use Ineersa\AgentCore\Application\Pipeline\PendingTransitionRecovery;
use Ineersa\AgentCore\Contract\ActiveRunContextInterface;
use Ineersa\AgentCore\Contract\AgentRunnerInterface;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
use Ineersa\AgentCore\Contract\EventStoreInterface;
use Ineersa\AgentCore\Contract\Exception\RunContextNotLoadedException;
use Ineersa\AgentCore\Contract\Replay\RunStateRebuilderInterface;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Domain\Event\RunEvent;
use Ineersa\AgentCore\Domain\Message\AdvanceRun;
use Ineersa\AgentCore\Domain\Message\ApplyCommand;
use Ineersa\AgentCore\Domain\Message\StartRun;
use Ineersa\AgentCore\Domain\Message\StartRunPayload;
use Ineersa\AgentCore\Domain\Run\RunMetadata;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Run\StartRunInput;
use Ineersa\AgentCore\Tests\Support\PreparedEventStoreSeeder;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactStatusEnum;
use Ineersa\CodingAgent\Agent\Artifact\AgentChildRunDirectory;
use Ineersa\CodingAgent\Agent\Execution\AgentResumeCommandReader;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Agent\Execution\SubagentCommandPolicy;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Runtime\Messenger\OwnerRunInitializationMiddleware;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\ChildRunFixture;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class OwnerRunInitializationMiddlewareTest extends IsolatedKernelTestCase
{
    /** @var list<string> */
    private array $runIds = [];

    protected function tearDown(): void
    {
        try {
            foreach ($this->runIds as $runId) {
                $this->registry()->release($runId);
            }
            self::getContainer()->get('messenger.transport.run_control')->reset();
        } finally {
            parent::tearDown();
        }
    }

    public function testConsumedResumeRedeliveryDoesNotReapplyOrDisturbLaterWork(): void
    {
        $container = self::getContainer();
        $run = $this->reserve();
        $bus = $container->get('agent.command.bus');
        $receive = static fn (object $message) => $bus->dispatch(new Envelope($message, [new ReceivedStamp('run_control')]));
        $receive($this->start($run));
        $parent = $this->reserve();
        ChildRunFixture::create($container, $parent, 'agent_resume_target', $run);
        // A continuation is consumed only for the invocation that the child works for.
        $reserve = static function (string $lifecycleId) use ($container, $parent, $run): string {
            $container->get(DeferredSubagentBatchRepository::class)->reserveBatch(
                $lifecycleId, $parent, 1, $lifecycleId.'-call', 0, new \DateTimeImmutable('+1 hour'),
                new DeferredSubagentBatchChildIntentDTO($run, 'agent_resume_target', 'scout', 'task', 'model', 'medium', resumeAfterSequence: 1),
            );

            return AgentResumeCommandReader::commandKey($run, $lifecycleId);
        };
        $first = $reserve('resume-first');
        $events = $container->get(EventStoreInterface::class);
        $commands = $container->get(CommandStoreInterface::class);
        $command = static fn (string $key, bool $tagged = true): ApplyCommand => new ApplyCommand(
            $run, 0, $key, 1, $key, 'follow_up',
            ['message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => $key]], 'metadata' => $tagged ? ['agent_task' => ['artifact_id' => 'agent_resume_target']] : []]],
        );
        $drain = function (string $key) use ($container, $run): void {
            // Exercise the real mailbox boundary without invoking an LLM worker.
            $state = $this->registry()->requireLoaded($run);
            $result = $container->get(AdvanceRunHandler::class)->handle(
                new AdvanceRun($run, $state->turnNo, $key, 1, $key),
                $state->with(['currentOperation' => null, 'activeStepId' => null]),
            );
            PreparedEventStoreSeeder::commitBeforePublication($container, $state->runId, $state->lastSeq, $result->events, $result->postCommitActions);
            $container->get(PendingTransitionRecovery::class)->recover($run);
            $this->registry()->release($run);
        };
        $receive($command($first));
        $drain('drain-first');
        $this->assertSame([], $commands->pending($run));
        $before = iterator_to_array($events->rangeFor($run, 1, \PHP_INT_MAX));
        $receive($command($first));
        $downstream = $this->createMock(MiddlewareInterface::class);
        $downstream->expects($this->never())->method('handle');
        $container->get(OwnerRunInitializationMiddleware::class)->handle(
            new Envelope($command($first), [new ReceivedStamp('run_control')]),
            new StackMiddleware($downstream),
        );
        $this->assertEquals($before, iterator_to_array($events->rangeFor($run, 1, \PHP_INT_MAX)));
        $this->assertSame([], $commands->pending($run));

        $later = $reserve('resume-later');
        $receive($command($later));
        $pending = $commands->pending($run);
        $this->assertCount(1, $pending);
        $before = iterator_to_array($events->rangeFor($run, 1, \PHP_INT_MAX));
        $state = $this->registry()->requireLoaded($run);
        $receive($command($first));
        $this->assertSame($state, $this->registry()->requireLoaded($run));
        $this->assertEquals($pending, $commands->pending($run));
        $this->assertEquals($before, iterator_to_array($events->rangeFor($run, 1, \PHP_INT_MAX)));
        $drain('drain-later');

        $receive($command('ordinary', false));
        $drain('drain-ordinary');
        $this->assertSame([], $commands->pending($run));
        $receive($command('ordinary', false));
        $this->assertCount(1, $commands->pending($run), 'Untagged completed command IDs remain reusable.');
        $all = iterator_to_array($events->rangeFor($run, 1, \PHP_INT_MAX));
        $applied = array_values(array_filter($all, static fn (RunEvent $event): bool => 'agent_command_applied' === $event->type));
        $this->assertSame([$first, $later, 'ordinary'], array_column(array_map(static fn (RunEvent $event): array => $event->payload, $applied), 'idempotency_key'));
        $this->assertCount(3, array_filter($all, static fn (RunEvent $event): bool => 'turn_advanced' === $event->type));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testConsumedResumeReleasesReconstructedTerminalChildOnly(bool $terminal): void
    {
        $container = self::getContainer();
        $parent = $this->reserve();
        $run = $this->childId();
        ChildRunFixture::create($container, $parent, 'agent_resume_target', $run);
        $bus = $container->get('agent.command.bus');
        $receive = static fn (object $message) => $bus->dispatch(new Envelope($message, [new ReceivedStamp('run_control')]));
        $receive($this->childStart($run, $parent));
        $resume = static fn (string $key): ApplyCommand => new ApplyCommand($run, 0, $key, 1, $key, 'follow_up', [
            'message' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'task']], 'metadata' => ['agent_task' => ['artifact_id' => 'agent_resume_target']]],
        ]);
        $receive($resume('same-resume'));
        $state = $this->registry()->requireLoaded($run);
        $result = $container->get(AdvanceRunHandler::class)->handle(new AdvanceRun($run, $state->turnNo, 'drain', 1, 'drain'), $state->with(['currentOperation' => null, 'activeStepId' => null]));
        PreparedEventStoreSeeder::commitBeforePublication($container, $state->runId, $state->lastSeq, $result->events, $result->postCommitActions);
        $container->get(PendingTransitionRecovery::class)->recover($run);
        $events = $container->get(EventStoreInterface::class);
        if ($terminal) {
            PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'agent_end', ['reason' => 'completed']));
        }
        $this->registry()->release($run);
        $before = iterator_to_array($events->rangeFor($run, 1, \PHP_INT_MAX));
        $downstream = $this->createMock(MiddlewareInterface::class);
        $downstream->expects($this->never())->method('handle');
        $container->get(OwnerRunInitializationMiddleware::class)->handle(new Envelope($resume('same-resume'), [new ReceivedStamp('run_control')]), new StackMiddleware($downstream));
        $this->assertEquals($before, iterator_to_array($events->rangeFor($run, 1, \PHP_INT_MAX)));
        $this->assertSame([], $container->get(CommandStoreInterface::class)->pending($run));
        if ($terminal) {
            $this->expectException(RunContextNotLoadedException::class);
            $this->registry()->requireLoaded($run);
        } else {
            $this->assertSame(RunStatus::Running, $this->registry()->requireLoaded($run)->status);
            $receive($resume('distinct-resume'));
            $this->assertCount(1, $container->get(CommandStoreInterface::class)->pending($run));
        }
    }

    public function testEnqueuedChildStartIsAcceptedByFreshOwnerDirectory(): void
    {
        $container = self::getContainer();
        $parent = $this->reserve();
        $identity = new ChildRunIdentityDTO($parent, $this->childId(), 'agent_fresh', 'scout', 'task');
        ChildRunFixture::create($container, $parent, $identity->artifactId, $identity->childRunId);
        $input = new StartRunInput([], $identity->childRunId, new RunMetadata(session: ['kind' => 'agent_child', 'parent_run_id' => $parent], model: 'test-model'));
        $container->get(AgentRunnerInterface::class)->start($input);
        $queued = $container->get('messenger.transport.run_control')->getSent()[0];
        $this->assertInstanceOf(StartRun::class, $queued->getMessage());
        $freshDirectory = new AgentChildRunDirectory($container->get(DeferredSubagentChildRepository::class));
        $this->assertSame(AgentArtifactStatusEnum::Pending, $freshDirectory->locate($identity->childRunId)->status);
        $events = $container->get(EventStoreInterface::class);
        $this->assertNull($events->latestSequenceFor($identity->childRunId));
        self::$kernel->shutdown();
        self::bootKernel(['environment' => 'test', 'debug' => false]);
        $container = self::getContainer();
        $freshRegistry = $container->get(ActiveRunContextInterface::class);
        $events = $container->get(EventStoreInterface::class);
        $container->get('agent.command.bus')->dispatch($queued->with(new ReceivedStamp('run_control')));
        $this->assertSame(RunStatus::Running, $freshRegistry->requireLoaded($identity->childRunId)->status);
        $this->assertSame($parent, $freshRegistry->requireLoaded($identity->childRunId)->parentRunId);
        $this->assertSame(1, $events->latestSequenceFor($identity->childRunId));
        $container->get('agent.command.bus')->dispatch($queued->with(new ReceivedStamp('run_control')));
        $this->assertSame(1, $events->latestSequenceFor($identity->childRunId), 'Launch redelivery must not append a second StartRun.');
    }

    public function testExplicitReservedStartCreatesQueuedStateOnlyAtOwnerEntry(): void
    {
        $run = $this->reserve();
        $start = $this->start($run);
        self::getContainer()->get('agent.command.bus')->dispatch($start);
        try {
            $this->registry()->requireLoaded($run);
            $this->fail('Producer dispatch must not admit the reserved run.');
        } catch (RunContextNotLoadedException $exception) {
            $this->assertStringContainsString($run, $exception->getMessage());
        }

        $this->consume($start);
        $this->assertSame(RunStatus::Queued, $this->registry()->requireLoaded($run)->status);
        $this->assertNull(self::getContainer()->get(EventStoreInterface::class)->latestSequenceFor($run));
    }

    public function testOrdinaryFollowUpCannotCreateReservedButEmptyRun(): void
    {
        $run = $this->reserve();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('requires canonical history');
        $this->consume(new ApplyCommand($run, 0, 'follow', 1, 'follow', 'follow_up'));
    }

    public function testUnknownRunCannotBeAdmittedEvenByStart(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unregistered run');
        $this->consume($this->start('unregistered'));
    }

    public function testPriorOperationalEvidenceWithMissingArchiveCannotBecomeQueued(): void
    {
        $run = $this->reserve();
        self::getContainer()->get(RunOperationalProjectionRepository::class)->replace(new RunState($run, RunStatus::Completed, lastSeq: 12));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('prior execution evidence');
        $this->consume($this->start($run));
    }

    public function testReservedChildCancellationPreservesParentIdentityBeforeStart(): void
    {
        $parent = $this->reserve();
        $entry = ChildRunFixture::create(self::getContainer(), $parent, 'agent_reserved', $this->childId());
        $this->consume(new ApplyCommand($entry->agentRunId, 0, 'cancel', 1, 'cancel', 'cancel'));
        $state = $this->registry()->requireLoaded($entry->agentRunId);
        $this->assertSame($parent, $state->parentRunId);
        $projection = self::getContainer()->get(RunOperationalProjectionRepository::class)->find($entry->agentRunId);
        $this->assertSame($parent, $projection->parentRunId);
        $this->assertSame($parent, $projection->ownerSessionId);
    }

    public function testLateCancelOfAChildCallIsDroppedAndLogged(): void
    {
        $c = self::getContainer();
        $parent = $this->reserve();
        $run = $this->childId();
        ChildRunFixture::create($c, $parent, 'agent_cancel_target', $run);
        $middleware = new OwnerRunInitializationMiddleware($this->registry(), $c->get(EventStoreInterface::class), $c->get(RunStateRebuilderInterface::class),
            $c->get(HatfieldSessionStore::class), $c->get(AgentChildRunDirectory::class), $c->get(RunLockManager::class),
            $logger = new TestLogger(), $c->get(PendingTransitionRecovery::class), $c->get(RunOperationalStatusReaderInterface::class),
            $c->get(AgentResumeCommandReader::class), $c->get(SubagentCommandPolicy::class));
        $latest = $c->get(DeferredSubagentBatchRepository::class)->findLatestOfChild($run)->lifecycleId;
        $passed = [];
        foreach (['earlier call' => 'earlier', 'current call, not interrupted' => $latest, 'user' => null] as $sender => $invocation) {
            $downstream = $this->createStub(MiddlewareInterface::class);
            $downstream->method('handle')->willReturnCallback(static function (Envelope $envelope) use (&$passed, $sender): Envelope {
                $passed[] = $sender;

                return $envelope;
            });
            $payload = null === $invocation ? [] : [SubagentCommandPolicy::INVOCATION => $invocation];
            $middleware->handle(new Envelope(new ApplyCommand($run, 0, $sender, 1, $sender, 'cancel', $payload), [new ReceivedStamp('run_control')]), new StackMiddleware($downstream));
        }

        $this->assertSame(['user'], $passed);
        $dropped = array_values(array_filter($logger->records, static fn (array $record): bool => 'subagent.late_cancel_dropped' === $record['message']));
        $this->assertSame([[$run, 'earlier'], [$run, $latest]], array_map(static fn (array $record): array => [$record['context']['run_id'], $record['context']['batch_lifecycle_id']], $dropped));
        $this->assertNotSame('', $dropped[0]['context']['reason']);
    }

    public function testRecoveryOccursOnceUntilExplicitRelease(): void
    {
        $run = $this->reserve();
        PreparedEventStoreSeeder::append(self::getContainer()->get(EventStoreInterface::class), RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'test-model']]]));
        $this->consume($this->start($run));
        $first = $this->registry()->requireLoaded($run);
        $this->assertSame(1, $first->lastSeq);
        $this->consume($this->start($run));
        $this->assertSame($first, $this->registry()->requireLoaded($run));
        $this->registry()->release($run);
        $this->consume($this->start($run));
        $this->assertNotSame($first, $this->registry()->requireLoaded($run));
        $this->assertSame(1, $this->registry()->requireLoaded($run)->lastSeq);
    }

    public function testSynchronousOwnerRedeliveryRecoversAfterPublicationFailureWithoutDuplicateStart(): void
    {
        $run = $this->reserve();
        $this->registry()->createNew($run);
        $events = self::getContainer()->get(EventStoreInterface::class);
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'test-model']], 'step_id' => 'start']));
        try {
            $this->registry()->replaceCurrent(new RunState($run, RunStatus::Running, lastSeq: -1));
            $this->fail('Projection validation must fail after the canonical append.');
        } catch (ValidationFailedException $exception) {
            $this->assertNotEmpty($exception->getMessage());
        }
        $sync = new SyncTransport(self::getContainer()->get('agent.command.bus'));
        $sync->send(new Envelope($this->start($run), [new SentStamp($sync::class, 'run_control')]));
        $state = $this->registry()->requireLoaded($run);
        $this->assertSame(RunStatus::Running, $state->status);
        $this->assertSame('test-model', $state->model);
        $this->assertSame(1, $state->lastSeq);
        $this->assertCount(1, iterator_to_array($events->rangeFor($run, 1, \PHP_INT_MAX)));
        $sent = self::getContainer()->get('messenger.transport.run_control')->getSent();
        $this->assertCount(1, $sent);
        $this->assertInstanceOf(AdvanceRun::class, $sent[0]->getMessage());
    }

    public function testEmptyRecoveryProductIsRejectedWithoutPublishingQueuedState(): void
    {
        $run = $this->reserve();
        $events = self::getContainer()->get(EventStoreInterface::class);
        PreparedEventStoreSeeder::append($events, RunEvent::forAppend($run, 0, 'run_started', ['payload' => ['metadata' => ['model' => 'test-model']]]));
        $replay = $this->createMock(RunStateRebuilderInterface::class);
        $replay->expects($this->once())->method('rebuildIfStale')->willReturn(RunStateReplayResult::noEvents());
        $middleware = new OwnerRunInitializationMiddleware($this->registry(), $events, $replay,
            self::getContainer()->get(HatfieldSessionStore::class),
            self::getContainer()->get(AgentChildRunDirectory::class),
            self::getContainer()->get(RunLockManager::class),
            new NullLogger(), self::getContainer()->get(PendingTransitionRecovery::class), self::getContainer()->get(RunOperationalStatusReaderInterface::class), self::getContainer()->get(AgentResumeCommandReader::class), self::getContainer()->get(SubagentCommandPolicy::class));
        try {
            $middleware->handle(new Envelope($this->start($run), [new ReceivedStamp('run_control')]), new StackMiddleware());
            $this->fail('Empty recovery must not admit queued state.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('produced no state', $exception->getMessage());
        }
        $this->expectException(RunContextNotLoadedException::class);
        $this->registry()->requireLoaded($run);
    }

    #[DataProvider('lateStartTerminalKinds')]
    public function testLateStartOnTerminalChildDoesNotReviveAndLeavesChildUnloaded(string $kind): void
    {
        $container = self::getContainer();
        $parent = $this->reserve();
        $identity = new ChildRunIdentityDTO(
            $parent,
            $this->childId(),
            'agent_terminal_'.$kind,
            'scout',
            'task',
        );
        ChildRunFixture::create($container, $parent, $identity->artifactId, $identity->childRunId);

        $events = $container->get(EventStoreInterface::class);
        $registry = $this->registry();
        if ('completed' === $kind) {
            $input = new StartRunInput(
                [],
                $identity->childRunId,
                new RunMetadata(session: ['kind' => 'agent_child', 'parent_run_id' => $parent], model: 'test-model'),
            );
            $container->get(AgentRunnerInterface::class)->start($input);
            $queued = $container->get('messenger.transport.run_control')->getSent()[0];
            $this->assertInstanceOf(StartRun::class, $queued->getMessage());
            $container->get('agent.command.bus')->dispatch($queued->with(new ReceivedStamp('run_control')));
            $this->assertSame(RunStatus::Running, $registry->requireLoaded($identity->childRunId)->status);
            PreparedEventStoreSeeder::append(
                $events,
                RunEvent::forAppend($identity->childRunId, 0, 'agent_end', ['reason' => 'completed']),
            );
            $registry->release($identity->childRunId);
            $late = $queued;
        } else {
            $container->get('agent.command.bus')->dispatch(
                (new Envelope(new ApplyCommand($identity->childRunId, 0, 'cancel', 1, 'cancel-'.$kind, 'cancel')))
                    ->with(new ReceivedStamp('run_control')),
            );
            $projection = $container->get(RunOperationalProjectionRepository::class)->find($identity->childRunId);
            $this->assertNotNull($projection);
            $this->assertSame(RunStatus::Cancelled, $projection->status);
            $this->assertSame($parent, $projection->parentRunId);
            try {
                $registry->requireLoaded($identity->childRunId);
                $this->fail('Cancel-before-start must already release the finished child.');
            } catch (RunContextNotLoadedException $exception) {
                // Production cancel already released the finished child. Continue with late StartRun.
                $this->assertStringContainsString($identity->childRunId, $exception->getMessage());
            }
            $late = new Envelope($this->childStart($identity->childRunId, $parent), [new ReceivedStamp('run_control')]);
        }

        $beforeSeq = $events->latestSequenceFor($identity->childRunId);
        $this->assertNotNull($beforeSeq);
        $container->get('agent.command.bus')->dispatch($late);

        $this->assertSame($beforeSeq, $events->latestSequenceFor($identity->childRunId));
        $projection = $container->get(RunOperationalProjectionRepository::class)->find($identity->childRunId);
        $this->assertNotNull($projection);
        $this->assertSame($parent, $projection->parentRunId);
        $this->assertSame($parent, $projection->ownerSessionId);
        $this->assertTrue($container->get(RunRelationshipReaderInterface::class)->isAgentChild($identity->childRunId));
        $this->expectException(RunContextNotLoadedException::class);
        $registry->requireLoaded($identity->childRunId);
    }

    public static function lateStartTerminalKinds(): iterable
    {
        yield 'completed child' => ['completed'];
        yield 'cancel before start' => ['cancelled'];
    }

    public function testRecoveredParentConflictIsRejectedBeforePublication(): void
    {
        $container = self::getContainer();
        $parent = $this->reserve();
        $entry = ChildRunFixture::create($container, $parent, 'agent_conflict', $this->childId());
        $this->registry()->createNew($entry->agentRunId);
        PreparedEventStoreSeeder::append(
            $container->get(EventStoreInterface::class),
            RunEvent::forAppend($entry->agentRunId, 0, 'run_started', ['payload' => ['metadata' => [
                'model' => 'test-model',
                'session' => ['kind' => 'agent_child', 'parent_run_id' => 'conflicting-parent'],
            ]]]),
        );
        $this->registry()->release($entry->agentRunId);

        try {
            $this->consume($this->childStart($entry->agentRunId, $parent));
            $this->fail('Conflicting recovered ownership must not be published.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('parent identity conflicts with child reservation', $exception->getMessage());
        }
        $projection = $container->get(RunOperationalProjectionRepository::class)->find($entry->agentRunId);
        $this->assertNotNull($projection);
        $this->assertSame($parent, $projection->parentRunId);
        $this->assertSame($parent, $projection->ownerSessionId);
        $this->assertSame(0, $projection->lastEventSequence);
        $this->expectException(RunContextNotLoadedException::class);
        $this->registry()->requireLoaded($entry->agentRunId);
    }

    private function reserve(): string
    {
        return $this->runIds[] = self::getContainer()->get(HatfieldSessionStore::class)->createSession('owner boundary');
    }

    private function childId(): string
    {
        // The shared owner directory caches successful lookups across methods.
        return $this->runIds[] = Uuid::v7()->toRfc4122();
    }

    private function registry(): ActiveRunContextInterface
    {
        return self::getContainer()->get(ActiveRunContextInterface::class);
    }

    private function start(string $run): StartRun
    {
        return new StartRun($run, 0, 'start', 1, 'start', new StartRunPayload(metadata: new RunMetadata(model: 'test-model')));
    }

    private function childStart(string $run, string $parent): StartRun
    {
        return new StartRun(
            $run,
            0,
            'start',
            1,
            'start-late-'.$run,
            new StartRunPayload(
                metadata: new RunMetadata(session: ['kind' => 'agent_child', 'parent_run_id' => $parent], model: 'test-model'),
            ),
        );
    }

    private function consume(object $message): void
    {
        self::getContainer()->get(OwnerRunInitializationMiddleware::class)->handle(new Envelope($message, [new ReceivedStamp('run_control')]), new StackMiddleware());
    }
}
