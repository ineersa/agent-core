<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Messenger;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeCommand;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueBrokerSupervisor;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueBrokerTopology;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueuePaths;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\SqliteQueue\Client;
use Ineersa\SqliteQueue\Exception\TransportException as ClientTransportException;
use Ineersa\SqliteQueue\Messenger\BrokerConnection;
use Ineersa\SqliteQueue\Messenger\Transport;
use Ineersa\SqliteQueue\ValueObject\QueueName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

/**
 * The consume command's own idle WAIT: one wait across the worker's queues,
 * cancelled by a stop signal, refused across brokers.
 *
 * @covers \Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeCommand
 */
final class LlmFiberConsumeIdleWaitTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = TestDirectoryIsolation::createProjectTempDir('llm-fiber-idle-wait');
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->tmpDir);
    }

    #[RequiresPhpExtension('pcntl')]
    public function testStopSignalCancelsTheIdleWaitOnBothToolQueues(): void
    {
        $locator = $this->createStub(AppExecutableLocator::class);
        $locator->method('path')->willReturn(\dirname(__DIR__, 4).'/bin/console');
        $locator->method('command')->willReturn([\PHP_BINARY, \dirname(__DIR__, 4).'/bin/console']);
        $supervisor = new SessionSqliteQueueBrokerSupervisor(new TestLogger(), new RuntimeProcessConfig($locator, $this->tmpDir), readyTimeoutSeconds: 15.0);
        $paths = SessionSqliteQueuePaths::forSession($this->tmpDir.'/.hatfield/sessions', 'idle-wait');
        $receivers = [];
        try {
            $supervisor->start($paths, SessionSqliteQueueBrokerTopology::requiredConnections(1, 1));
            $connect = static fn (): Client => Client::connect($paths->endpointPath);
            foreach (['tool', 'agent'] as $name) {
                $receivers[$name] = new Transport(new BrokerConnection($connect), new QueueName($name), new PhpSerializer(), new BrokerConnection($connect), $paths->endpointPath);
            }
            $logger = new TestLogger();
            $dispatcher = new EventDispatcher();
            $command = null;
            $idle = 0;
            // Runs before the command's wait listener: the signal arrives once the worker suspends in WAIT.
            $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event) use (&$command, &$idle): void {
                if ($event->isWorkerIdle() && 1 === ++$idle) {
                    EventLoop::defer(static function () use ($command): void {
                        $command->handleSignal(\SIGTERM);
                    });
                }
            });
            $bus = new TestMessageBus();
            $command = new LlmFiberConsumeCommand(
                new RoutableMessageBus(new ServiceLocator(['default' => static fn (): TestMessageBus => $bus]), $bus),
                new ServiceLocator(array_map(static fn (Transport $receiver): \Closure => static fn (): Transport => $receiver, $receivers)),
                $dispatcher,
                'idle-session',
                $logger,
            );
            $input = new ArrayInput(['--transport' => 'tool', '--memory-limit' => (string) (memory_get_usage(true) + 64 * 1024 * 1024)]);
            $input->bind($command->getDefinition());

            $this->assertSame(0, $command->run($input, new BufferedOutput()));
            $this->assertSame(1, $idle, 'The cancelled WAIT ends the stopped worker without another idle pass.');
            $cancelled = array_values(array_filter($logger->records, static fn (array $record): bool => 'llm_fiber_consume.queue_wait_cancelled' === ($record['context']['event_type'] ?? null)));
            $this->assertCount(1, $cancelled);
            $this->assertSame('debug', $cancelled[0]['level']);
            $this->assertSame('idle-session', $cancelled[0]['context']['session_id']);
            $this->assertSame(['tool', 'agent'], $cancelled[0]['context']['transport_names']);
        } finally {
            foreach ($receivers as $receiver) {
                $receiver->close();
            }
            $supervisor->shutdownUntil(microtime(true) + 5.0);
        }
    }

    public function testReceiversOnDifferentBrokersAreRefused(): void
    {
        $connect = static fn (): never => throw new \LogicException('No broker is contacted before the receivers are checked.');
        $receivers = [];
        foreach (['tool' => '/broker-a.sock', 'agent' => '/broker-b.sock'] as $name => $endpoint) {
            $receiver = new Transport(new BrokerConnection($connect), new QueueName($name), new PhpSerializer(), new BrokerConnection($connect), $this->tmpDir.$endpoint);
            $receivers[$name] = static fn (): Transport => $receiver;
        }
        $bus = new TestMessageBus();
        $command = new LlmFiberConsumeCommand(
            new RoutableMessageBus(new ServiceLocator(['default' => static fn (): TestMessageBus => $bus]), $bus),
            new ServiceLocator($receivers),
            new EventDispatcher(),
            'idle-session',
        );
        $input = new ArrayInput(['--transport' => 'tool']);
        $input->bind($command->getDefinition());

        $this->expectExceptionObject(new \LogicException('Fiber execution receivers must share one queue broker.'));
        $command->run($input, new BufferedOutput());
    }

    #[DataProvider('waitFailures')]
    public function testOnlyTheStopCancellationEndsTheWaitQuietly(\Throwable $failure, bool $requestStop, bool $handled): void
    {
        $stop = new DeferredCancellation();
        if ($requestStop) {
            $stop->cancel();
        }

        $this->assertSame($handled, (new \ReflectionMethod(LlmFiberConsumeCommand::class, 'isStopCancellation'))->invoke(null, $stop, $failure));
    }

    /** @return iterable<string, array{\Throwable, bool, bool}> */
    public static function waitFailures(): iterable
    {
        $direct = new CancelledException();
        $single = new TransportException('Wait cancelled', 0, $direct);
        $double = new TransportException('Could not wait', 0, new ClientTransportException('Broker exchange cancelled', 0, $direct));
        $failure = new TransportException('Broker lost');

        yield 'direct stop cancellation' => [$direct, true, true];
        yield 'single wrapped stop cancellation' => [$single, true, true];
        yield 'double wrapped stop cancellation' => [$double, true, true];
        yield 'double wrapped unrelated cancellation' => [$double, false, false];
        yield 'direct unrelated cancellation' => [$direct, false, false];
        yield 'transport failure' => [$failure, false, false];
        yield 'transport failure after stop' => [$failure, true, false];
    }
}
