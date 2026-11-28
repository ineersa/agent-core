<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Messenger;

use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Doctrine\ORM\EntityManagerInterface;
use Ineersa\AgentCore\Application\Handler\ToolBatchCollector;
use Ineersa\AgentCore\Contract\CommandStoreInterface;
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
use Ineersa\CodingAgent\Application\Message\DTO\DeliverBackgroundCompletionDTO;
use Ineersa\CodingAgent\Config\ModelResolver;
use Ineersa\CodingAgent\Entity\DeferredSubagentBatchRepository;
use Ineersa\CodingAgent\Entity\DeferredSubagentChildRepository;
use Ineersa\CodingAgent\Entity\DeferredToolCompletionRepository;
use Ineersa\CodingAgent\Extension\ExtensionHookRegistry;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Runtime\Messenger\FiberMessageExecutionStrategy;
use Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeCommand;
use Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeWaitSubscriber;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueBrokerSupervisor;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueuePaths;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\Support\SubmissionFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\Hatfield\ExtensionApi\ExtensionApiInterface;
use Ineersa\HatfieldExt\Hatfield360\Hatfield360Extension;
use Ineersa\SqliteQueue\Client;
use Ineersa\SqliteQueue\Messenger\TransportFactory;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Contracts\Service\ServiceProviderInterface;

use function Amp\async;
use function Amp\ByteStream\splitLines;
use function Amp\Socket\listen;

/**
 * @covers \Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeCommand
 * @covers \Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeWaitSubscriber
 */
final class LlmFiberConsumeCommandTest extends IsolatedKernelTestCase
{
    public function testRegisteredExtensionPushReachesEstablishedRunMailboxBeforeAnyToolCall(): void
    {
        $container = self::getContainer();
        $fixture = new SubmissionFixture($container);
        $directory = TestDirectoryIsolation::createOsTempDir('mail');
        $endpoint = $directory.'/m.sock';
        $server = listen('unix://'.$endpoint);
        $environment = [
            'HATFIELD_SESSION_ID' => $fixture->parent,
            'H360_MAIL_ENDPOINT' => $endpoint,
            'H360_STATUS_LAUNCH_ID' => 'launch',
            'H360_STATUS_TOKEN' => 'credential',
        ];
        $previous = [];
        foreach ($environment as $key => $value) {
            $previous[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        $replySlot = getenv('HATFIELD_CODE_MODE_REPLY_SLOT');
        putenv('HATFIELD_CODE_MODE_REPLY_SLOT');
        $deadline = new TimeoutCancellation(5);
        $dispatcher = $container->get('event_dispatcher');
        $queued = new DeferredFuture();
        $onSend = static function (SendMessageToTransportsEvent $event) use ($queued): void {
            if ($event->getEnvelope()->getMessage() instanceof DeliverBackgroundCompletionDTO) {
                $queued->complete();
            }
        };
        $dispatcher->addListener(SendMessageToTransportsEvent::class, $onSend);
        try {
            (new Hatfield360Extension())->register($container->get(ExtensionApiInterface::class));
            $peer = async(static function () use ($server, $deadline): void {
                $socket = $server->accept($deadline);
                self::assertNotNull($socket);
                try {
                    $lines = splitLines($socket, $deadline);
                    $lines->valid();
                    self::assertSame(['type' => 'hello', 'launchId' => 'launch', 'token' => 'credential'], json_decode($lines->current(), true, flags: \JSON_THROW_ON_ERROR));
                    $socket->write("{\"type\":\"hello\",\"ok\":true,\"name\":\"wren\"}\n{\"type\":\"mail\",\"message\":{\"id\":\"startup-mail\",\"from\":\"heron\",\"text\":\"Before any tool call\",\"replyTo\":null,\"sentAt\":1}}\n");
                } finally {
                    $socket->close();
                }
            });
            $onStart = static function (WorkerStartedEvent $event) use ($queued, $deadline): void {
                try {
                    $queued->getFuture()->await($deadline);
                } finally {
                    $event->getWorker()->stop();
                }
            };
            $dispatcher->addListener(WorkerStartedEvent::class, $onStart);
            try {
                $command = $container->get(LlmFiberConsumeCommand::class);
                $this->assertSame(0, $command->run(new ArrayInput(['--transport' => 'tool']), new BufferedOutput()));
            } finally {
                $dispatcher->removeListener(WorkerStartedEvent::class, $onStart);
            }
            $peer->await($deadline);
            $transport = $container->get('messenger.transport.run_control');
            $this->assertInstanceOf(InMemoryTransport::class, $transport);
            $sent = $transport->getSent();
            $this->assertCount(1, $sent);
            $message = $sent[0]->getMessage();
            $this->assertInstanceOf(DeliverBackgroundCompletionDTO::class, $message);
            $this->assertSame($fixture->parent, $message->runId());
            $this->assertSame('startup-mail', $message->origin['message_attribution']['message_id']);
            $this->assertSame('heron', $message->origin['message_attribution']['sender']);
            $container->get('agent.command.bus')->dispatch($sent[0]->with(new ReceivedStamp('run_control')));
            $mailbox = $container->get(CommandStoreInterface::class);
            $this->assertTrue($mailbox->has($fixture->parent, $message->identity));
            $this->assertFalse($mailbox->has($fixture->child, $message->identity));
        } finally {
            $dispatcher->removeListener(SendMessageToTransportsEvent::class, $onSend);
            putenv(false === $replySlot ? 'HATFIELD_CODE_MODE_REPLY_SLOT' : 'HATFIELD_CODE_MODE_REPLY_SLOT='.$replySlot);
            $server->close();
            TestDirectoryIsolation::removeDirectory($directory);
            foreach ($previous as $key => [$value, $env, $serverValue]) {
                putenv(false === $value ? $key : $key.'='.$value);
                unset($_ENV[$key], $_SERVER[$key]);
                if (null !== $env) {
                    $_ENV[$key] = $env;
                }
                if (null !== $serverValue) {
                    $_SERVER[$key] = $serverValue;
                }
            }
        }
    }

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
        $batches->reserveBatch('mixed-batch', $parent, 1, 'child-call', 0, new \DateTimeImmutable('+1 minute'), new DeferredSubagentBatchChildIntentDTO(1, 'mixed-child', 'agent_mixed', 'scout', 'task', 'test/model', 'medium'));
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

    public function testSharedConsumerRenewsActiveLeasesAndDrainsBeforeSettlingOnStop(): void
    {
        // Real broker expiry and native Worker settlement cannot be proved by an
        // in-memory receiver. The 8s cancellation is a safety cap, not a delay.
        $directory = TestDirectoryIsolation::createProjectTempDir('fiber-leases');
        $console = \dirname(__DIR__, 4).'/bin/console';
        $executable = $this->createStub(AppExecutableLocator::class);
        $executable->method('path')->willReturn($console);
        $executable->method('command')->willReturn([\PHP_BINARY, __DIR__.'/Fixtures/short-lease-broker.php', $console]);
        $logger = new TestLogger();
        $broker = new SessionSqliteQueueBrokerSupervisor($logger, new RuntimeProcessConfig($executable, $directory));
        $paths = SessionSqliteQueuePaths::forSession($directory.'/.hatfield/sessions', 'leases');
        $release = new DeferredFuture();
        $entered = new DeferredFuture();
        $calls = [];
        $handled = [];
        $client = null;
        $tool = null;
        $agent = null;
        $command = null;
        $running = null;
        $cancel = new TimeoutCancellation(8);

        try {
            $broker->start($paths);
            $factory = new TransportFactory();
            $tool = $factory->createTransport('sqlite-queue://tool?endpoint='.rawurlencode($paths->endpointPath), [], new PhpSerializer());
            $agent = $factory->createTransport('sqlite-queue://agent?endpoint='.rawurlencode($paths->endpointPath), [], new PhpSerializer());
            $tool->send(new Envelope((object) ['label' => 'tool']));
            $agent->send(new Envelope((object) ['label' => 'agent']));
            $bus = new class($release, $entered, $calls) implements MessageBusInterface {
                /** @param list<string> $calls */
                public function __construct(private DeferredFuture $release, private DeferredFuture $entered, private array &$calls)
                {
                }

                public function dispatch(object $message, array $stamps = []): Envelope
                {
                    $envelope = Envelope::wrap($message, $stamps);
                    $this->calls[] = $envelope->getMessage()->label;
                    if (2 === \count($this->calls)) {
                        $this->entered->complete();
                    }
                    $this->release->getFuture()->await();

                    return $envelope;
                }
            };
            $requests = $factory->createTransport('sqlite-queue://code_mode_requests?endpoint='.rawurlencode($paths->endpointPath), [], new PhpSerializer());
            $receivers = new ServiceLocator(['tool' => static fn () => $tool, 'agent' => static fn () => $agent, 'code_mode_requests' => static fn () => $requests]);
            $dispatcher = new EventDispatcher();
            $dispatcher->addListener(WorkerMessageHandledEvent::class, static function (WorkerMessageHandledEvent $event) use (&$handled): void {
                $handled[] = $event->getReceiverName();
            });
            $buses = new ServiceLocator(['default' => static fn () => $bus]);
            $command = new LlmFiberConsumeCommand(new RoutableMessageBus($buses, $bus), $receivers, $dispatcher, new ExtensionHookRegistry(), $logger);
            // Earlier kernels in this PHPUnit process are outside the worker's
            // lease/drain contract; do not let their retained memory stop it.
            $input = new ArrayInput(['--transport' => 'tool', '--keepalive' => 1, '--memory-limit' => (string) (memory_get_usage(true) + 64 * 1024 * 1024)]);
            $input->bind($command->getDefinition());
            $running = async(static fn () => $command->run($input, new BufferedOutput()));
            $entered->getFuture()->await($cancel);

            // This unrenewed receipt is claimed AFTER both handlers entered.
            // Broker WAIT wakes at its expiry, hence after both original leases.
            $client = Client::connect($paths->endpointPath);
            $client->send('expiry', 'clock');
            $clock = $client->receive('expiry');
            $this->assertNotNull($clock);
            $command->handleSignal(\SIGTERM);
            $this->assertFalse($running->isComplete(), 'Stop must drain suspended handlers, not abandon them.');
            $this->assertTrue($client->wait('expiry', 4_000, $cancel));
            $this->assertNull($client->receive('tool'), 'Renewed tool receipt must not be reclaimable after its original lease.');
            $this->assertNull($client->receive('agent'), 'Renewed agent receipt must not be reclaimable after its original lease.');
            $this->assertTrue($broker->supervise(), 'The expiry witness must come from the live broker.');
            $this->assertNotEmpty(array_filter($logger->records, static fn (array $record): bool => 'Renewing Fiber execution leases via Revolt timer.' === $record['message']));

            $tool->send(new Envelope((object) ['label' => 'after-stop']));
            $this->assertSame([], $handled, 'Neither blocked handler has settled early.');
            $release->complete();
            $this->assertSame(0, $running->await($cancel));
            $this->assertEqualsCanonicalizing(['tool', 'agent'], $calls);
            $this->assertEqualsCanonicalizing(['tool', 'agent'], $handled);
            $queued = $client->receive('tool');
            $this->assertNotNull($queued, 'Stopping must leave newly queued work for a replacement consumer.');
            $this->assertStringContainsString('after-stop', $queued->body);
            $client->acknowledge($queued->receipt);
            $this->assertNull($client->receive('tool'), 'Drained tool delivery must be acknowledged.');
            $this->assertNull($client->receive('agent'), 'Drained agent delivery must be acknowledged.');
        } finally {
            if (!$release->isComplete()) {
                $release->complete();
            }
            $command?->handleSignal(\SIGTERM);
            try {
                $running?->await(new TimeoutCancellation(3));
            } finally {
                $tool?->close();
                $agent?->close();
                $client?->close();
                $broker->shutdownUntil(microtime(true) + 5.0);
                TestDirectoryIsolation::removeDirectory($directory);
            }
        }
    }

    public function testCompiledContainerRegistersFiberLlmConsumeCommandAndWaitSubscriber(): void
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
            $this->assertNotContains(
                \SIGALRM,
                $signals,
                'Amp/UvDriver defers pcntl_alarm; Fiber llm keepalive must use Revolt EventLoop::repeat.',
            );
        }

        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = $container->get('event_dispatcher');
        $found = false;
        foreach ($dispatcher->getListeners() as $eventListeners) {
            foreach ($eventListeners as $listener) {
                if (\is_array($listener) && ($listener[0] ?? null) instanceof LlmFiberConsumeWaitSubscriber) {
                    $found = true;
                    break 2;
                }
            }
        }
        $this->assertTrue($found, 'LlmFiberConsumeWaitSubscriber must be registered on the event dispatcher.');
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
            new ExtensionHookRegistry(),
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
        $receivers = [];
        $factories = [];
        $names = 'tool' === $role ? ['tool', 'agent', 'code_mode_requests'] : ['llm'];
        foreach ($names as $index => $name) {
            $receiver = new class($name, intdiv($total, \count($names)) + ($index < $total % \count($names) ? 1 : 0), null !== $failure) implements KeepaliveReceiverInterface {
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
            $receivers[$name] = $receiver;
            $factories[$name] = static fn () => $receiver;
        }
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
        $command = new LlmFiberConsumeCommand(new RoutableMessageBus($buses, $bus), new ServiceLocator($factories), $dispatcher, new ExtensionHookRegistry());
        $input = new ArrayInput(['--transport' => $role, '--memory-limit' => (string) (memory_get_usage(true) + 64 * 1024 * 1024)]);
        $input->bind($command->getDefinition());
        $output = new BufferedOutput();
        $this->assertSame(0, $command->run($input, $output));
        $this->assertSame($capacity, $peak);
        $this->assertCount($total, $entered);
        $this->assertCount($total, array_unique($entered));
        $this->assertEqualsCanonicalizing($entered, $completed);
        $this->assertEqualsCanonicalizing($entered, $handled);
        $acknowledged = array_merge(...array_values(array_map(static fn ($receiver): array => $receiver->acknowledged, $receivers)));
        $this->assertEqualsCanonicalizing($entered, $acknowledged);
        $this->assertNotNull($worker);
        $worker->keepalive(1);
        foreach ($receivers as $receiver) {
            $this->assertSame(0, $receiver->keepalives, 'Settled deliveries must no longer receive keepalives.');
        }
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
        $empty = new class implements ReceiverInterface {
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
        $receivers = new ServiceLocator(['tool' => static fn () => $receiver, 'agent' => static fn () => $empty, 'code_mode_requests' => static fn () => $empty]);
        $buses = new ServiceLocator(['default' => static fn () => $bus]);
        $command = new LlmFiberConsumeCommand(new RoutableMessageBus($buses, $bus), $receivers, $dispatcher, new ExtensionHookRegistry());
        // PHPUnit's earlier kernels can already exceed the production limit.
        // This proof measures the identity map, not the suite process's RSS.
        $input = new ArrayInput(['--transport' => 'tool', '--memory-limit' => (string) (memory_get_usage(true) + 64 * 1024 * 1024)]);
        $input->bind($command->getDefinition());
        $this->assertSame(0, $command->run($input, new BufferedOutput()));

        return $receiver->acknowledged;
    }
}
