<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Messenger;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeferredSubagentBatchLifecycleService;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\Lifecycle\DeliverDeferredSubagentBatchLifecycleMessage;
use Ineersa\CodingAgent\Runtime\Messenger\WorkerFailedEventSubscriber;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocatorInterface;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Messenger\Worker;

/**
 * Test thesis: normalized deferred batch run_control messages must resolve at least one
 * Messenger handler on agent.command.bus in the compiled container.
 *
 * @coversNothing
 */
final class DeferredSubagentRunControlHandlersWiringTest extends IsolatedKernelTestCase
{
    #[DataProvider('runControlMessageProvider')]
    public function testAgentCommandBusHandlersLocatorResolvesHandler(
        object $message,
        string $expectedHandlerClass,
    ): void {
        /** @var HandlersLocatorInterface $handlersLocator */
        $handlersLocator = self::getContainer()->get('agent.command.bus.messenger.handlers_locator');

        $handlers = iterator_to_array($handlersLocator->getHandlers(new Envelope($message)));
        $this->assertNotEmpty($handlers, 'Expected at least one handler for '.$message::class);

        $matched = false;
        foreach ($handlers as $descriptor) {
            $this->assertInstanceOf(HandlerDescriptor::class, $descriptor);
            $this->assertIsCallable($descriptor->getHandler());
            if (str_starts_with($descriptor->getName(), $expectedHandlerClass.'::')) {
                $matched = true;
                break;
            }
        }

        $this->assertTrue(
            $matched,
            \sprintf(
                'Expected a handler descriptor named %s::__invoke among %d descriptor(s) for %s.',
                $expectedHandlerClass,
                \count($handlers),
                $message::class,
            ),
        );
    }

    /** 0.4.3 queued three more message classes. Their work is found again when the worker starts. */
    public function testQueueLeftByAnOlderReleaseDoesNotStopTheConsumer(): void
    {
        $container = self::getContainer();
        $serializer = $container->get('messenger.transport.native_php_serializer');
        $stored = json_decode((string) file_get_contents(\dirname(__DIR__).'/Fixtures/upgrade-0.4.3/run-control-queue.json'), true, flags: \JSON_THROW_ON_ERROR);
        $transport = new class($serializer, $stored) implements TransportInterface {
            /** @var list<object> */
            public array $handled = [];
            public int $rejections = 0;

            /** @param list<array{body: string}> $queue */
            public function __construct(private SerializerInterface $serializer, private array $queue)
            {
            }

            public function get(): iterable
            {
                return array_map($this->serializer->decode(...), array_splice($this->queue, 0, 1));
            }

            public function send(Envelope $envelope): Envelope
            {
                $this->queue[] = $this->serializer->encode($envelope);

                return $envelope;
            }

            public function ack(Envelope $envelope): void
            {
                $this->handled[] = $envelope->getMessage();
            }

            public function reject(Envelope $envelope): void
            {
                ++$this->rejections;
            }
        };
        $logger = new TestLogger();
        $events = new EventDispatcher();
        $events->addSubscriber(new SendFailedMessageForRetryListener(
            new ServiceLocator(['run_control' => static fn () => $transport]),
            new ServiceLocator(['run_control' => static fn () => new MultiplierRetryStrategy(maxRetries: 1, delayMilliseconds: 0)]),
            $logger,
        ));
        $events->addSubscriber($container->get(WorkerFailedEventSubscriber::class));
        (new Worker(['run_control' => $transport], $container->get('agent.command.bus'), $events))->run(['sleep' => 0, 'stop_when_empty' => true]);

        $this->assertEquals(new DeliverDeferredSubagentBatchLifecycleMessage('6f1c8f0e-3f0b-5c55-9b8e-2f6f1f2f3a4b'), array_last($transport->handled));
        $this->assertCount(5, $transport->handled, 'Each removed message is sent for its one retry; the known one is handled.');
        $this->assertSame(4, $transport->rejections, 'Each removed message is dropped after that retry.');
        $this->assertCount(4, array_filter($logger->records, static fn (array $record): bool => 'critical' === $record['level']), 'Each drop is logged.');
    }

    /**
     * @return array<string, array{0: object, 1: class-string}>
     */
    public static function runControlMessageProvider(): array
    {
        return [
            'DeliverDeferredSubagentBatchLifecycleMessage' => [
                new DeliverDeferredSubagentBatchLifecycleMessage(
                    batchLifecycleId: 'batch-wiring-deliver',
                ),
                DeferredSubagentBatchLifecycleService::class,
            ],
        ];
    }
}
