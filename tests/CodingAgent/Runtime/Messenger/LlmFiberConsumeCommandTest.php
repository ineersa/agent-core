<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Messenger;

use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Contract\Tool\DeferredToolCompletionStatusEnum;
use Ineersa\AgentCore\Contract\Tool\ToolBatchStoreInterface;
use Ineersa\AgentCore\Domain\Message\ExecuteToolCall;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Domain\Tool\DeferredToolCompletionCorrelation;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\LlmPlatformAdapter;
use Ineersa\AgentCore\Infrastructure\SymfonyAi\Retry\AmpRetryClock;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestToolBatchRegistration;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Launch\DeferredSubagentBatchChildIntentDTO;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Entity\DeferredToolCompletionRepository;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Runtime\Exception\ZstdCodecUnavailableException;
use Ineersa\CodingAgent\Runtime\Messenger\FiberMessageExecutionStrategy;
use Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeCommand;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * @covers \Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeCommand
 */
final class LlmFiberConsumeCommandTest extends IsolatedKernelTestCase
{
    public function testToolWorkerAdmitsThirtyTwoBlockedHandlersAcrossBothQueues(): void
    {
        $this->assertWorkerAdmission('tool', 32, 32);
    }

    public function testLlmWorkerStillBoundsSimultaneouslyBlockedHandlers(): void
    {
        $this->assertWorkerAdmission('llm', 12, 10);
    }

    public function testWorkerReleasesDeliveryIdentityOnPlainFailure(): void
    {
        $this->assertWorkerAdmission('tool', 2, 2, 'plain');
    }

    public function testWorkerReleasesDeliveryIdentityOnEnvelopeAwareFailure(): void
    {
        $this->assertWorkerAdmission('tool', 2, 2, 'envelope');
    }

    public function testToolConsumerRetainsOnlySnapshotsBeyondFormerRecycleBoundary(): void
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $store = self::getContainer()->get(ProcessStore::class);
        $sessions = self::getContainer()->get(HatfieldSessionStore::class);
        $parent = $sessions->createSession('Mixed worker snapshots');
        $sessions->updateMetadata($parent, ['reasoning' => 'high']);
        $record = $store->insertRecord(['pid' => 1, 'session_id' => $parent, 'tool_call_id' => 'shell', 'started_at' => new \DateTimeImmutable()]);
        TestToolBatchRegistration::register(
            self::getContainer()->get(ToolBatchCollector::class),
            self::getContainer()->get(ToolBatchStoreInterface::class),
            $parent, 1, 'shell-step',
            [new ExecuteToolCall($parent, 1, 'shell-step', 1, 'shell-key', 'shell', 'bash', [], 0)],
        );
        $batches = self::getContainer()->get(DeferredSubagentBatchRepository::class);
        $batches->reserveBatch('mixed-batch', $parent, 1, 'child-call', 0, new \DateTimeImmutable('+1 minute'), new DeferredSubagentBatchChildIntentDTO('mixed-child', 'agent_mixed', 'scout', 'task', 'test/model', 'medium'));
        $children = self::getContainer()->get(DeferredSubagentChildRepository::class);
        $deferred = self::getContainer()->get(DeferredToolCompletionRepository::class);
        $invocation = new DeferredToolCompletionCorrelation('mixed-code', $parent, 1, 'step', 1, 'key', 'code-call', 'code_mode', [], 0);
        TestToolBatchRegistration::registerDeferredInvocation(self::getContainer()->get(ToolBatchStoreInterface::class), $invocation);
        $deferred->registerPending($invocation);
        $models = self::getContainer()->get(ModelResolver::class);
        $relationships = self::getContainer()->get(RunOperationalProjectionRepository::class);
        $relationships->replace(new RunState($parent, RunStatus::Running));
        $this->assertSame([$record], array_column($store->fetchForegroundTools($parent), 'id'));
        $manager->clear();
        $release = new DeferredFuture();
        $held = null;
        $calls = 0;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WorkerMessageHandledEvent::class, static function (WorkerMessageHandledEvent $event) use ($manager, $release): void {
            if (300 === $event->getEnvelope()->getMessage()->id) {
                self::assertSame([], $manager->getUnitOfWork()->getIdentityMap());
                $release->complete();
            }
        });
        $acknowledged = $this->runSnapshotConsumer(300, $dispatcher, static function (int $id) use ($store, $manager, $sessions, $parent, $record, $batches, $children, $deferred, $models, $relationships, $release, &$held, &$calls): void {
            ++$calls;
            $processes = $store->fetchForegroundTools($parent);
            self::assertSame($record, $processes[0]->id);
            self::assertNotNull($batches->findByLifecycleId('mixed-batch'));
            self::assertNotNull($children->findByChildRunId('mixed-child'));
            self::assertNull($deferred->statusForRunAndToolCall($parent, 'no-deferred'));
            self::assertSame(DeferredToolCompletionStatusEnum::Pending, $deferred->findMetadataByDeferredId('mixed-code')?->status);
            self::assertSame('mixed-code', $deferred->findByRunAndToolCall($parent, 'code-call')?->deferredId);
            self::assertTrue($sessions->exists($parent));
            self::assertContains($parent, array_column($sessions->listSessions(), 'sessionId'));
            self::assertSame('high', $sessions->findModelMetadata($parent)?->reasoning);
            self::assertSame('high', $models->resolveInitialReasoning(null, $parent));
            self::assertNotNull($relationships->findRelationship($parent));
            if (1 === $id) {
                $held = $children->findByChildRunId('mixed-child');
                $release->getFuture()->await();
                self::assertSame('mixed-child', $held?->childRunId);
            }
            self::assertSame([], $manager->getUnitOfWork()->getIdentityMap());
        });
        $this->assertSame(300, $calls);
        $this->assertSame(300, $acknowledged);
        $this->assertNotNull($held);
        $this->assertSame([], $manager->getUnitOfWork()->getIdentityMap());
    }

    public function testCompiledContainerRegistersFiberLlmConsumeCommand(): void
    {
        $container = self::getContainer();

        /** @var LlmFiberConsumeCommand $command */
        $command = $container->get(LlmFiberConsumeCommand::class);

        $platform = $container->get(LlmPlatformAdapter::class);
        $retryClock = (new \ReflectionProperty($platform, 'clock'))->getValue($platform);
        $this->assertInstanceOf(AmpRetryClock::class, $retryClock, 'LLM retries must yield instead of using the global NativeClock.');

        $attribute = (new \ReflectionClass($command))->getAttributes(AsCommand::class)[0] ?? null;
        $this->assertNotNull($attribute);
        $this->assertSame('hatfield:messenger:consume-llm', $attribute->newInstance()->name);

        $definition = $command->getDefinition();
        $this->assertTrue($definition->hasOption('memory-limit'));
        $this->assertTrue($definition->hasOption('keepalive'));
        $this->assertFalse($definition->hasOption('sleep'));
        $this->assertFalse($definition->hasOption('bus'));
        $this->assertFalse($definition->hasOption('concurrency'));

        if (SignalRegistry::isSupported()) {
            $signals = $command->getSubscribedSignals();
            $this->assertContains(\SIGTERM, $signals);
            $this->assertContains(\SIGINT, $signals);
            $this->assertContains(\SIGQUIT, $signals);
            $this->assertContains(\SIGHUP, $signals);
            $this->assertNotContains(
                \SIGALRM,
                $signals,
                'Amp/UvDriver defers pcntl_alarm; Fiber llm keepalive must use Revolt EventLoop::repeat.',
            );

            $stockConsume = $container->get('console.command.messenger_consume_messages');
            $stockSignals = $stockConsume->getSubscribedSignals();
            foreach ([\SIGTERM, \SIGINT, \SIGQUIT, \SIGALRM, \SIGHUP] as $stockSignal) {
                $this->assertContains($stockSignal, $stockSignals, 'Stock Messenger workers must keep their default stop signals and handle hangup.');
            }
        }
    }

    /** Extensions load after the console took over the signals and before the worker exists: a stop signal of that time counts. */
    #[TestWith(['llm'])]
    #[TestWith(['tool'])]
    public function testAStopSignalThatCameBeforeTheWorkerExistedStopsIt(string $role): void
    {
        foreach ([\SIGTERM, \SIGINT, \SIGQUIT, \SIGHUP] as $signal) {
            $this->assertPreWorkerStopSignalStopsTheWorker($role, $signal);
        }
    }

    public function testExecuteUsesFixedLlmAdmissionLimit(): void
    {
        $concurrency = 10;
        $receiver = new class implements ReceiverInterface {
            public function get(): iterable
            {
                return [];
            }

            public function ack(Envelope $envelope): void
            {
            }

            public function reject(Envelope $envelope): void
            {
            }
        };

        $bus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return Envelope::wrap($message, $stamps);
            }
        };

        $receivers = new class($receiver) implements ContainerInterface {
            public function __construct(private ReceiverInterface $receiver)
            {
            }

            public function get(string $id): mixed
            {
                if ('llm' !== $id) {
                    throw new \InvalidArgumentException($id);
                }

                return $this->receiver;
            }

            public function has(string $id): bool
            {
                return 'llm' === $id;
            }
        };

        $buses = new class($bus) implements ServiceProviderInterface {
            public function __construct(private MessageBusInterface $bus)
            {
            }

            public function get(string $id): mixed
            {
                return $this->bus;
            }

            public function has(string $id): bool
            {
                return true;
            }

            public function getProvidedServices(): array
            {
                return ['default' => MessageBusInterface::class];
            }
        };

        $dispatcher = new EventDispatcher();
        $capturedLimit = null;
        $dispatcher->addListener(
            WorkerStartedEvent::class,
            static function (WorkerStartedEvent $event) use (&$capturedLimit): void {
                $worker = $event->getWorker();
                $strategyRef = new \ReflectionProperty($worker, 'messageExecutionStrategy');
                $strategy = $strategyRef->getValue($worker);
                self::assertInstanceOf(FiberMessageExecutionStrategy::class, $strategy);
                $limitRef = new \ReflectionProperty($strategy, 'concurrencyLimit');
                $capturedLimit = $limitRef->getValue($strategy);
                $worker->stop();
            },
        );

        $command = new LlmFiberConsumeCommand(
            new RoutableMessageBus($buses, $bus),
            $receivers,
            $dispatcher,
            'test-session',
        );

        $output = new BufferedOutput();
        $input = new ArrayInput([
            '--memory-limit' => '256M',
        ]);
        $input->bind($command->getDefinition());

        $status = $command->run($input, $output);

        $this->assertSame(0, $status);
        $this->assertSame($concurrency, $capturedLimit);
        // The banner wraps at the terminal width (80 columns without a TTY).
        $this->assertStringContainsString(
            \sprintf('Fiber concurrency %d', $concurrency),
            (string) preg_replace('/\s+/', ' ', $output->fetch()),
        );
    }

    public function testUndecodableCompressedDeliveryExitsWithTheCodecCodeWithoutSettlingIt(): void
    {
        $receiver = new class implements ReceiverInterface {
            /** @var list<string> */
            public array $settled = [];

            public function get(): iterable
            {
                throw new ZstdCodecUnavailableException();
            }

            public function ack(Envelope $envelope): void
            {
                $this->settled[] = 'ack';
            }

            public function reject(Envelope $envelope): void
            {
                $this->settled[] = 'reject';
            }
        };
        $bus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return Envelope::wrap($message, $stamps);
            }
        };
        $logger = new TestLogger();
        $command = new LlmFiberConsumeCommand(
            new RoutableMessageBus(new ServiceLocator(['default' => static fn (): MessageBusInterface => $bus]), $bus),
            new ServiceLocator(['llm' => static fn (): ReceiverInterface => $receiver]),
            new EventDispatcher(),
            'test-session',
            $logger,
        );
        $output = new BufferedOutput();
        $input = new ArrayInput(['--memory-limit' => '256M']);
        $input->bind($command->getDefinition());

        $status = $command->run($input, $output);

        $this->assertSame(LlmFiberConsumeCommand::EXIT_ZSTD_CODEC_UNAVAILABLE, $status);
        $this->assertSame([], $receiver->settled);
        $records = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => 'consumer.zstd_codec_unavailable' === ($record['context']['event_type'] ?? null),
        ));
        $this->assertCount(1, $records);
        $this->assertSame('critical', $records[0]['level']);
        $this->assertInstanceOf(ZstdCodecUnavailableException::class, $records[0]['context']['exception']);
        $this->assertStringContainsString('lacks the zstd extension', (string) preg_replace('/\s+/', ' ', $output->fetch()));
    }

    private function assertPreWorkerStopSignalStopsTheWorker(string $role, int $signal): void
    {
        $receiver = $this->createMock(ReceiverInterface::class);
        $receiver->expects($this->never())->method('get');
        $bus = $this->createStub(MessageBusInterface::class);
        $dispatcher = new EventDispatcher();
        // Ends a worker that missed the signal; one that did not is never idle.
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            $event->getWorker()->stop();
        });
        $command = new LlmFiberConsumeCommand(
            new RoutableMessageBus(new ServiceLocator(['default' => static fn () => $bus]), $bus),
            new ServiceLocator([$role => static fn () => $receiver]),
            $dispatcher,
            'test-session',
        );
        $input = new ArrayInput(['--transport' => $role]);
        $input->bind($command->getDefinition());

        $this->assertFalse($command->handleSignal($signal));
        if (\SIGHUP === $signal) {
            $this->assertFalse($command->handleSignal($signal), 'A repeated hangup stays idempotent.');
        }
        $this->assertSame(0, $command->run($input, new BufferedOutput()));
    }

    private function assertWorkerAdmission(string $role, int $total, int $capacity, ?string $failure = null): void
    {
        $release = new DeferredFuture();
        $entered = [];
        $completed = [];
        $active = 0;
        $peak = 0;
        $bus = new class($release, $entered, $completed, $active, $peak, $capacity, $failure) implements MessageBusInterface {
            /**
             * @param list<string> $entered
             * @param list<string> $completed
             */
            public function __construct(
                private DeferredFuture $release,
                private array &$entered,
                private array &$completed,
                private int &$active,
                private int &$peak,
                private int $capacity,
                private ?string $failure,
            ) {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                $id = $envelope->getMessage()->id;
                $this->entered[] = $id;
                ++$this->active;
                $this->peak = max($this->peak, $this->active);
                if ($this->capacity === \count($this->entered)) {
                    Assert::assertSame([], $this->completed, 'Every initial handler must enter before any is released.');
                    $this->release->complete();
                }
                try {
                    // Safety cap only: the last admitted handler opens the barrier.
                    $this->release->getFuture()->await(new TimeoutCancellation(2));
                    $this->completed[] = $id;
                } finally {
                    --$this->active;
                }

                // Payload middleware can restore a different message object.
                // Settlement must use the delivery callback, not object lookup.
                $result = new Envelope(clone $envelope->getMessage(), array_merge(...array_values($envelope->all())));
                if ('plain' === $this->failure) {
                    throw new \RuntimeException('intentional handler failure');
                }
                if ('envelope' === $this->failure) {
                    throw new HandlerFailedException($result, [new \RuntimeException('intentional handler failure')]);
                }

                return $result;
            }
        };
        $receiver = new class($role, $total, null !== $failure) implements KeepaliveReceiverInterface {
            /** @var list<string> */
            public array $acknowledged = [];
            public int $keepalives = 0;
            private int $next = 0;

            public function __construct(private string $name, private int $total, private bool $expectFailure)
            {
            }

            public function get(): iterable
            {
                if ($this->next < $this->total) {
                    yield new Envelope((object) ['id' => $this->name.'-'.++$this->next]);
                }
            }

            public function ack(Envelope $envelope): void
            {
                $this->acknowledged[] = $envelope->getMessage()->id;
            }

            public function keepalive(Envelope $envelope, ?int $seconds = null): void
            {
                ++$this->keepalives;
            }

            public function reject(Envelope $envelope): void
            {
                Assert::assertTrue($this->expectFailure, 'Unexpected handler rejection.');
                $this->acknowledged[] = $envelope->getMessage()->id;
            }
        };
        $dispatcher = new EventDispatcher();
        $handled = [];
        $worker = null;
        $dispatcher->addListener(WorkerStartedEvent::class, static function (WorkerStartedEvent $event) use (&$worker): void {
            $worker = $event->getWorker();
        });
        $dispatcher->addListener(WorkerMessageHandledEvent::class, static function (WorkerMessageHandledEvent $event) use (&$handled): void {
            $handled[] = $event->getEnvelope()->getMessage()->id;
        });
        $dispatcher->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$handled, $failure): void {
            Assert::assertNotNull($failure);
            Assert::assertSame('intentional handler failure', $event->getThrowable() instanceof HandlerFailedException ? $event->getThrowable()->getPrevious()->getMessage() : $event->getThrowable()->getMessage());
            $handled[] = $event->getEnvelope()->getMessage()->id;
        });
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });
        $buses = new ServiceLocator(['default' => static fn () => $bus]);
        $command = new LlmFiberConsumeCommand(new RoutableMessageBus($buses, $bus), new ServiceLocator([$role => static fn () => $receiver]), $dispatcher, 'test-session');
        $input = new ArrayInput(['--transport' => $role, '--memory-limit' => (string) (memory_get_usage(true) + 64 * 1024 * 1024)]);
        $input->bind($command->getDefinition());
        $output = new BufferedOutput();
        $this->assertSame(0, $command->run($input, $output));
        $this->assertSame($capacity, $peak);
        $this->assertCount($total, $entered);
        $this->assertCount($total, array_unique($entered));
        $this->assertEqualsCanonicalizing($entered, $completed);
        $this->assertEqualsCanonicalizing($entered, $handled);
        $this->assertEqualsCanonicalizing($entered, $receiver->acknowledged);
        $this->assertNotNull($worker);
        $worker->keepalive(1);
        $this->assertSame(0, $receiver->keepalives, 'Settled deliveries must no longer receive keepalives.');
        // The banner wraps at the terminal width (80 columns without a TTY).
        $this->assertStringContainsString('Fiber concurrency '.('tool' === $role ? 'unlimited' : '10'), (string) preg_replace('/\s+/', ' ', $output->fetch()));
    }

    private function runSnapshotConsumer(int $messages, EventDispatcher $dispatcher, \Closure $handle): int
    {
        $receiver = new class($messages) implements ReceiverInterface {
            public int $acknowledged = 0;
            private int $next = 1;

            public function __construct(private int $messages)
            {
            }

            public function get(): iterable
            {
                if ($this->next <= $this->messages) {
                    yield new Envelope((object) ['id' => $this->next++]);
                }
            }

            public function ack(Envelope $envelope): void
            {
                ++$this->acknowledged;
            }

            public function reject(Envelope $envelope): void
            {
                Assert::fail('Unexpected rejection');
            }
        };
        $bus = new class($handle) implements MessageBusInterface {
            public function __construct(private \Closure $handle)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $envelope = Envelope::wrap($message, $stamps);
                ($this->handle)($envelope->getMessage()->id);

                return $envelope;
            }
        };
        // Source exhaustion stops admission, then drains the held sibling.
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });
        $receivers = new ServiceLocator(['tool' => static fn () => $receiver]);
        $buses = new ServiceLocator(['default' => static fn () => $bus]);
        $command = new LlmFiberConsumeCommand(new RoutableMessageBus($buses, $bus), $receivers, $dispatcher, 'test-session');
        // PHPUnit's earlier kernels can already exceed the production limit.
        // This proof measures the identity map, not the suite process's RSS.
        $input = new ArrayInput(['--transport' => 'tool', '--memory-limit' => (string) (memory_get_usage(true) + 64 * 1024 * 1024)]);
        $input->bind($command->getDefinition());
        $this->assertSame(0, $command->run($input, new BufferedOutput()));

        return $receiver->acknowledged;
    }
}
