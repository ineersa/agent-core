<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Messenger;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Ineersa\CodingAgent\Runtime\Exception\ZstdCodecUnavailableException;
use Ineersa\SqliteQueue\Messenger\Transport;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\ScopedEventDispatcher;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMemoryLimitListener;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\EventDispatcher\ListenerIntrospectionInterface;

/**
 * Controller-owned execution consumer with same-process Fiber concurrency.
 *
 * Stock messenger:consume --concurrency still uses Amp child processes. This
 * command keeps overlapping execution handlers in one PHP runtime, omits
 * ResetServicesListener so shared services survive overlap, renews sqlite-queue
 * leases with a Revolt timer (not SIGALRM), and owns the sqlite-queue native
 * idle WAIT: sleep=0 would otherwise busy-spin, and Transport::waitAny yields
 * through Amp so pending Fibers make progress while the queue is empty.
 */
#[AsCommand(
    name: self::NAME,
    description: 'Consume execution transport messages with same-process Fiber concurrency',
)]
final class LlmFiberConsumeCommand extends Command implements SignalableCommandInterface
{
    public const string NAME = 'hatfield:messenger:consume-llm';

    public const int KEEPALIVE_SECONDS = 5;

    public const string MEMORY_LIMIT = '256M';

    /** ConsumerSupervisor does not restart an llm consumer that exits with this code (EX_CONFIG). */
    public const int EXIT_ZSTD_CODEC_UNAVAILABLE = 78;

    private const int LLM_ADMISSION_LIMIT = 10;

    private const int IDLE_WAIT_BUDGET_MILLISECONDS = 1_000;

    private bool $shouldStop = false;

    private ?Worker $worker = null;

    /** Cancels the idle WAIT of the running worker on a stop signal or exit. */
    private ?DeferredCancellation $stop = null;

    /**
     * @param EventDispatcherInterface&ListenerIntrospectionInterface $eventDispatcher
     */
    public function __construct(
        private readonly RoutableMessageBus $routableBus,
        private readonly ContainerInterface $receiverLocator,
        private readonly EventDispatcherInterface $eventDispatcher,
        #[Autowire('%env(HATFIELD_SESSION_ID)%')]
        private readonly string $sessionId,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct();
        // Supervisor keeps these explicit in argv; configure them here so their
        // registration does not depend on the framework's protected hook.
        $this
            ->addOption('transport', null, InputOption::VALUE_REQUIRED, 'Execution role: llm or tool (includes agent)', 'llm')
            ->addOption('memory-limit', 'm', InputOption::VALUE_REQUIRED, 'The memory limit the worker can consume', self::MEMORY_LIMIT)
            ->addOption('keepalive', null, InputOption::VALUE_OPTIONAL, 'Keepalive interval in seconds', self::KEEPALIVE_SECONDS);
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        // SIGALRM is intentionally omitted. Console pcntl_alarm only fires after
        // Amp/Revolt resumes, so leases expire during Fiber HTTP. Keepalive uses
        // EventLoop::repeat below instead.
        return SignalRegistry::isSupported()
            ? [\SIGTERM, \SIGINT, \SIGQUIT, \SIGHUP]
            : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        if (null === $this->worker) {
            // The command still starts, extensions included: the worker stops as soon as it exists.
            $this->shouldStop = true;

            return false;
        }

        if ($this->shouldStop && \SIGINT === $signal) {
            return 0 === $previousExitCode ? 128 + $signal : $previousExitCode;
        }

        $this->logger?->info('Received signal {signal}.', [
            'signal' => $signal,
            'transport_names' => $this->worker->getMetadata()->getTransportNames(),
        ]);
        $this->worker->stop();
        $this->stop?->cancel();
        $this->shouldStop = true;

        return false;
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        // Do not arm Application::setAlarmInterval here. Under Amp/UvDriver,
        // pcntl_alarm is deferred until the Fiber resumes, so SIGALRM cannot
        // renew leases during provider HTTP. execute() schedules EventLoop::repeat.
        unset($input, $output);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $transport = $input->getOption('transport');
        if (!\in_array($transport, ['llm', 'tool'], true)) {
            throw new \InvalidArgumentException('--transport must be llm or tool.');
        }
        if (!$this->receiverLocator->has($transport)) {
            throw new \RuntimeException(\sprintf('The receiver "%s" does not exist.', $transport));
        }
        /** @var ReceiverInterface $receiver */
        $receiver = $this->receiverLocator->get($transport);
        $concurrency = 'tool' === $transport
            ? null
            : self::LLM_ADMISSION_LIMIT;
        $strategy = new FiberMessageExecutionStrategy($this->routableBus, $concurrency);

        $memoryLimit = (string) ($input->getOption('memory-limit') ?? self::MEMORY_LIMIT);
        $eventDispatcher = new ScopedEventDispatcher($this->eventDispatcher);
        $eventDispatcher->addSubscriber(new StopWorkerOnMemoryLimitListener(
            self::memoryLimitBytes($memoryLimit),
            $this->logger,
        ));
        $stop = $this->stop = new DeferredCancellation();
        // Receivers that are not sqlite-queue transports have no native WAIT.
        if ($receiver instanceof Transport) {
            // After the other idle listeners, as the stock worker sleeps after them.
            $eventDispatcher->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use ($receiver, $stop, $transport): void {
                if (!$event->isWorkerIdle() || $stop->isCancelled()) {
                    return;
                }
                try {
                    $receiver->waitAny([$receiver->queueName()], self::IDLE_WAIT_BUDGET_MILLISECONDS, $stop->getCancellation());
                } catch (CancelledException|TransportException $error) {
                    if (!self::isStopCancellation($stop, $error)) {
                        throw $error;
                    }
                    $this->logger?->debug('llm_fiber_consume.queue_wait_cancelled', [
                        'event_type' => 'llm_fiber_consume.queue_wait_cancelled',
                        'component' => 'llm_fiber_consume',
                        'session_id' => $this->sessionId,
                        'transport_names' => [$transport],
                    ]);
                }
            }, -10);
        }
        $io = new SymfonyStyle($input, $output);
        $io->success(\sprintf('Consuming messages from transport "%s" with Fiber concurrency %s.', $transport, null === $concurrency ? 'unlimited' : (string) $concurrency));
        $io->comment('Per-message service reset is disabled for overlapping handlers.');
        $io->comment('Quit the worker with CONTROL-C.');

        $this->worker = new Worker(
            [$transport => $receiver],
            $this->routableBus,
            $eventDispatcher,
            $this->logger,
            [],
            new Clock(),
            $strategy,
            [],
        );
        if ($this->shouldStop) {
            // A signal that came before the worker existed, as for the stock command.
            $this->worker->stop();
        }

        $keepaliveSeconds = null;
        if ($input->hasParameterOption('--keepalive')) {
            $keepaliveSeconds = (int) ($input->getOption('keepalive') ?? self::KEEPALIVE_SECONDS);
            if ($keepaliveSeconds < 1) {
                throw new \InvalidArgumentException('--keepalive must be a positive integer number of seconds.');
            }
        }

        $keepaliveWatcher = null;
        try {
            if (null !== $keepaliveSeconds) {
                $this->logger?->info('Arming Revolt keepalive timer.', [
                    'interval_seconds' => $keepaliveSeconds,
                    'transport_names' => [$transport],
                ]);
                // Revolt timer renews while Amp HTTP Fibers are suspended.
                $keepaliveWatcher = EventLoop::repeat((float) $keepaliveSeconds, function () use ($keepaliveSeconds): void {
                    if (null === $this->worker) {
                        return;
                    }
                    // Distinct from Worker::keepalive's "Sending keepalive request." so tests
                    // can prove the Revolt timer fired, not only the native Worker path.
                    $this->logger?->debug('Renewing Fiber execution leases via Revolt timer.', [
                        'transport_names' => $this->worker->getMetadata()->getTransportNames(),
                    ]);
                    $this->worker->keepalive($keepaliveSeconds);
                });
                EventLoop::unreference($keepaliveWatcher);
            }

            // sleep=0: the idle listener above owns the WAIT (Amp-safe).
            // LLM fetch size matches admission. Tools use Worker's finite default
            // fetch size without imposing a limit on in-flight handlers.
            $options = ['sleep' => 0];
            if (null !== $concurrency) {
                $options['fetch_size'] = $concurrency;
            }
            $this->worker->run($options);
        } catch (ZstdCodecUnavailableException $exception) {
            // The claim stays unsettled, so the durable delivery is redelivered after its
            // reservation expires. A restart could not decode it either. In-flight handlers
            // are cancelled below like any worker failure, and are redelivered later.
            $this->logger?->critical('llm.consumer.zstd_codec_unavailable', [
                'component' => 'LlmFiberConsumeCommand',
                'event_type' => 'consumer.zstd_codec_unavailable',
                'transport_names' => [$transport],
                'exception' => $exception,
            ]);
            $io->error($exception->getMessage());

            return self::EXIT_ZSTD_CODEC_UNAVAILABLE;
        } finally {
            if (null !== $keepaliveWatcher) {
                EventLoop::cancel($keepaliveWatcher);
            }
            $this->worker = null;
            $stop->cancel();
            $this->stop = null;
            $strategy->shutdown();
        }

        return Command::SUCCESS;
    }

    private static function isStopCancellation(DeferredCancellation $stop, \Throwable $error): bool
    {
        if (!$stop->isCancelled()) {
            return false;
        }

        // The queue client and Messenger transport can each wrap the original Amp cancellation.
        for ($current = $error; null !== $current; $current = $current->getPrevious()) {
            if ($current instanceof CancelledException) {
                return true;
            }
        }

        return false;
    }

    private static function memoryLimitBytes(string $memoryLimit): int
    {
        // Supervisor always passes Messenger-style shorthand (256M). PHP's
        // ini_parse_quantity accepts that form without copying Symfony's private parser.
        return ini_parse_quantity($memoryLimit);
    }
}
