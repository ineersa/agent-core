<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Controller;

use Ineersa\CodingAgent\Extension\Agent\ExtensionAgentJobRegistry;
use Ineersa\CodingAgent\Mcp\McpSessionLifecycleDispatcher;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeExceptionBoundary;
use Ineersa\CodingAgent\Runtime\Controller\Event\ControllerCommandEvent;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueBrokerSupervisor;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueBrokerTopology;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueEnv;
use Ineersa\CodingAgent\Runtime\Protocol\JsonlCodec;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeCommand;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Event\ControllerSessionShutdownEvent;
use Ineersa\CodingAgent\Session\Event\ControllerSessionStartingEvent;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

use function Amp\ByteStream\getStdin;
use function Amp\ByteStream\splitLines;

/**
 * Non-blocking headless controller using Revolt event loop.
 *
 * Orchestrates the controller event loop: reads JSONL commands from stdin,
 * rejects types without a handler, ACKs the rest immediately, dispatches
 * through Symfony EventDispatcher to focused per-type #[AsEventListener]
 * command handlers, and delegates event emit and LLM
 * consumer stdout polling to RuntimeEventEmitter via ConsumerStdoutPoller.
 *
 * Event sources:
 * - Committed canonical events: messenger consumers persist to events.jsonl, then
 *   stream mapped RuntimeEvent JSONL on stdout; ConsumerStdoutPoller forwards to TUI.
 * - Transient streaming deltas: LLM consumer stream subscribers on the same stdout pipe.
 * - events.jsonl is durable replay/recovery/export only — not the live 50ms event bus.
 *
 * Single-owner lock:
 * - Before orphan reaping / consumer launch, acquires a process-lifetime flock keyed by
 *   canonical runtime CWD + session ID so two live controllers never share session queues.
 * - Store is a dedicated FlockStore under %app.cwd%/.hatfield/tmp/controller-locks so
 *   source/worktree/PHAR controllers with the same project CWD converge (not kernel.project_dir).
 * - Lock is released only after consumers shut down (graceful path) or when the process dies.
 *
 * Command protocol:
 *   TUI → stdin JSONL → controller parses → emits command.ack → dispatches event
 *   (a type without a handler gets command.rejected instead, with no ACK)
 *   Controller → stdout JSONL → TUI reads events including command.ack
 *
 * @see ControllerCommandEvent
 * @see ConsumerSupervisor
 * @see RuntimeEventEmitter
 * @see ConsumerStdoutPoller
 */
final class HeadlessController
{
    private const array ORPHAN_CONSUMER_PATTERNS = ['messenger:consume'];

    /** 5s consumer supervision interval. */
    private const float SUPERVISE_INTERVAL = 5.0;

    /** One teardown budget for terminal output, consumers, background jobs and broker. */
    private const int SHUTDOWN_GRACE_NANOSECONDS = 5_000_000_000;

    private bool $shuttingDown = false;

    /**
     * Session identifier from HATFIELD_SESSION_ID env var.
     * Used to scope orphan cleanup to only this session's consumers.
     */
    private readonly string $sessionId;

    /** Held for the controller process lifetime after successful acquire. */
    private ?LockInterface $sessionOwnerLock = null;

    public function __construct(
        private readonly ConsumerSupervisor $consumerSupervisor,
        private readonly SessionSqliteQueueBrokerSupervisor $brokerSupervisor,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface $logger,
        private readonly RuntimeExceptionBoundary $boundary,
        private readonly RuntimeEventEmitter $emitter,
        /** Project-scoped factory (not FrameworkBundle default LockFactory). */
        private readonly LockFactory $sessionOwnerLockFactory,
        private readonly string $runtimeCwd,
        private readonly ExtensionAgentJobRegistry $extensionAgentJobRegistry,
        private readonly McpSessionLifecycleDispatcher $mcpLifecycleDispatcher,
        /**
         * Optional background process completion poller for sending
         * follow-up notifications when a backgrounded process finishes.
         * When provided, polls the DB for completed background processes
         * and sends append_message UserCommands to the agent session.
         */
        private readonly ?BackgroundProcessCompletionPoller $bgProcessCompletionPoller = null,
    ) {
        $this->sessionId = $_SERVER['HATFIELD_SESSION_ID'] ?? $_ENV['HATFIELD_SESSION_ID'] ?? 'unknown';
    }

    public function run(): int
    {
        $this->emitter->openStdout();

        // Wire fatal shutdown: when stdout write fails, the emitter needs to
        // trigger the full controller shutdown sequence (consumer supervision
        // + bg process cleanup) before stopping the event loop.
        $this->emitter->setFatalShutdownHandler(function (): void {
            $this->shutdown();
        });

        // Single live owner for this project+session before reaping or launching
        // consumers. Fail before runtime.ready so a second controller never shares
        // session broker queues with a healthy first owner.
        if (!$this->acquireSessionOwnerLock()) {
            return Command::FAILURE;
        }

        // Reap orphaned messenger:consume processes left behind by SIGKILL'd
        // previous runs. Only kills processes whose parent is init (ppid=1)
        // and whose CWD matches ours — never touches consumers owned by
        // a living controller instance.
        $this->killOrphanedConsumers();

        try {
            $this->startSessionBroker();
            // Exclusive bootstrap ownership: old consumers have been retired,
            // and no new run_control or execution consumer exists yet. Startup
            // cleanup uses the local metadata decisions.
            $this->dispatcher->dispatch(new ControllerSessionStartingEvent($this->sessionId));
        } catch (\Throwable $exception) {
            $this->brokerSupervisor->shutdownUntil(hrtime(true) + self::SHUTDOWN_GRACE_NANOSECONDS);
            $this->releaseSessionOwnerLock();

            throw $exception;
        }

        // Wire the consumer abandonment callback so the TUI sees a
        // protocol error when a consumer is permanently lost instead of
        // sitting on "Working..." indefinitely.
        $this->consumerSupervisor->onConsumerAbandoned(function (string $key, string $transportName, string $error): void {
            $this->emitter->emit(new RuntimeEvent(
                type: RuntimeEventTypeEnum::ProtocolError->value,
                runId: '',
                seq: 0,
                payload: [
                    'error' => $error,
                    'transport' => $transportName,
                ],
            ));
        });

        // The MCP consumer keeps the servers the client of the session gave in its own memory alone: one launched
        // in place of it is given them again. The first launch finds none, no run having started yet.
        $this->consumerSupervisor->onConsumerLaunched(function (string $transportName): void {
            if ('mcp' === $transportName) {
                $this->mcpLifecycleDispatcher->dispatchInitializeAgainForAReplacedConsumer();
            }
        });

        // Launch messenger consumers before advertising readiness. Clients that
        // send start_run immediately after runtime.ready must not race empty
        // run_control/llm queues under load.
        try {
            $this->consumerSupervisor->launch('run_control');
            // Admission is configured independently for the llm and tool roles.
            $this->consumerSupervisor->launch('llm');
            // One shared Fiber worker runs every tool. Deferred child launch releases admission before the child finishes.
            $this->consumerSupervisor->launch('tool');
            // - run_control consumes StartRun, ApplyCommand, run results, and
            //   AdvanceRun/CompactRun transitions as the single state owner
            // - llm consumes ExecuteLlmStep and ExecuteCompactionStep
            // - tool consumes generic tools and child launch/resume execution
            // - mcp consumes McpInitializeSessionCommand, McpRefreshCatalogCommand,
            //   and MCP-backed tool calls stamped by
            //   McpExecuteToolCallRoutingMiddleware.
            //   Exactly ONE mcp consumer per session — serialized MCP calls and
            //   single owner for STDIO child processes.
            // Scheduler consumer: dispatches recurring background tasks such as
            // session resource sampling and extension recurring jobs.  All future
            // periodic background work should use Scheduler scheduled tasks, not
            // ad-hoc TUI tick process spawning.
            $this->consumerSupervisor->launch('scheduler_default');
            $this->consumerSupervisor->launch('mcp');
            // Dedicated extension-agent worker: isolated from llm/tool/run_control so
            // extension Observer/Reflector jobs do not starve main run execution.
            // Console extension loading completes before controller startup.
            if ($this->extensionAgentJobRegistry->hasHandlers()) {
                $this->consumerSupervisor->launch('extension_agent');
            }
        } catch (\Throwable $exception) {
            $deadlineNanoseconds = hrtime(true) + self::SHUTDOWN_GRACE_NANOSECONDS;
            $this->consumerSupervisor->shutdownUntil($deadlineNanoseconds);
            $this->brokerSupervisor->shutdownUntil($deadlineNanoseconds);
            try {
                $this->dispatcher->dispatch(new ControllerSessionShutdownEvent($this->sessionId, deadlineNanoseconds: $deadlineNanoseconds));
            } catch (\Throwable $lifecycleException) {
                $this->logger->error('Controller session shutdown lifecycle failed after partial consumer launch', [
                    'component' => 'HeadlessController',
                    'event_type' => 'controller.session_startup_cleanup_lifecycle_failed',
                    'session_id' => $this->sessionId,
                    'exception' => $lifecycleException,
                ]);
            } finally {
                $this->releaseSessionOwnerLock();
            }

            throw $exception;
        }

        // Same event type/payload as before; emission now follows consumer launch.
        $this->emitter->emit(new RuntimeEvent(
            type: RuntimeEventTypeEnum::RuntimeReady->value,
            runId: '',
            seq: 0,
            payload: ['version' => '1.0', 'transport' => 'controller'],
        ));

        // Amp drains buffered lines as well as native readability. A single
        // fgets per readiness callback can strand the second command from a
        // cancel + history-select write inside PHP's stream buffer.
        EventLoop::queue(function (): void {
            foreach (splitLines(getStdin()) as $line) {
                if ($this->shuttingDown) {
                    return;
                }

                $trimmed = trim($line);
                if ('' !== $trimmed) {
                    $this->handleCommandLine($trimmed);
                }
            }

            if (!$this->shuttingDown) {
                // The parent TUI has disconnected. Shut down the owned workers
                // rather than leaving the controller event loop running orphaned.
                $this->logger->warning('Controller stdin EOF — parent process disconnected, shutting down', [
                    'component' => 'HeadlessController',
                    'event_type' => 'stdin_eof',
                    'session_id' => $this->sessionId,
                ]);
                $this->shutdown();
            }
        });

        // Poll all messenger consumer stdout pipes for committed + streaming RuntimeEvents.
        $stdoutPoller = new ConsumerStdoutPoller(
            $this->consumerSupervisor,
            $this->emitter,
            $this->boundary,
            $this->logger,
        );
        $stdoutPoller->startPollLoop(0.01);

        // Poll background_process DB table for completed, explicitly-backgrounded
        // processes and send follow-up notifications to the agent session.
        // This mirrors pi's bg-process.ts finalizeBackgroundProcess behavior.
        $this->bgProcessCompletionPoller?->startPollLoop();

        // Consumer supervision: check child process health.
        EventLoop::repeat(self::SUPERVISE_INTERVAL, function (): void {
            if ($this->shuttingDown) {
                return;
            }

            if (!$this->brokerSupervisor->supervise()) {
                $this->shutdown(new RuntimeEvent(
                    type: RuntimeEventTypeEnum::ProtocolError->value,
                    runId: '',
                    seq: 0,
                    payload: [
                        'error' => 'Session sqlite-queue broker exited after readiness. Stopping the session without reconnecting or replaying uncertain queue operations.',
                        'fatal' => true,
                    ],
                ));

                return;
            }

            $this->consumerSupervisor->supervise();
        });

        // Graceful shutdown on termination signals.
        EventLoop::onSignal(\SIGTERM, function (): void {
            $this->shutdown();
        });
        EventLoop::onSignal(\SIGINT, function (): void {
            $this->shutdown();
        });

        EventLoop::run();

        return Command::SUCCESS;
    }

    // ── Command handling ─────────────────────────────────────────────────

    private function handleCommandLine(string $line): void
    {
        $command = $this->decodeCommand($line);
        if (null === $command) {
            return;
        }

        // A type without a handler would otherwise be ACKed and silently dropped.
        $eventName = ControllerCommandEvent::NAME_PREFIX.$command->type;
        if (!$this->dispatcher->hasListeners($eventName)) {
            $this->logger->warning('Controller rejected unsupported command type', [
                'component' => 'HeadlessController',
                'event_type' => 'controller.command_unsupported',
                'command_type' => $command->type,
                'command_id' => $command->id,
                'run_id' => $command->runId ?? '',
                'session_id' => $this->sessionId,
            ]);
            $this->emitCommandRejected($command, 'Unsupported command type.');

            return;
        }

        // ACK immediately before any processing.
        $this->ackCommand($command);

        // Dispatch via Symfony EventDispatcher under the per-type event name to
        // the #[AsEventListener] handler(s) for this command type. Handlers do
        // not wait for owner work; messages go to async Messenger transports.
        try {
            $emit = $this->emitter->emit(...);
            $event = new ControllerCommandEvent($command, $emit, $this->sessionId);
            $this->dispatcher->dispatch($event, $eventName);
        } catch (\Throwable $e) {
            // Delegate capture=0 rethrow to boundary.
            // If we reach here, capture mode is enabled.
            $this->boundary->catch($e, 'headless_controller.command_dispatch_failed', [
                'command_type' => $command->type,
                'command_id' => $command->id,
            ]);

            // Capture mode: log and emit a command_rejected event so
            // the TUI shows the user what happened.
            $this->logger->error('Controller command dispatch failed', [
                'command_type' => $command->type,
                'command_id' => $command->id,
                'exception' => $e,
            ]);
            $this->emitCommandRejected($command, $e->getMessage());
        }
    }

    private function decodeCommand(string $line): ?RuntimeCommand
    {
        try {
            return JsonlCodec::decodeCommand($line);
        } catch (\Throwable $e) {
            $this->emitter->emit(new RuntimeEvent(
                type: RuntimeEventTypeEnum::ProtocolError->value,
                runId: '',
                seq: 0,
                payload: ['error' => \sprintf('JSONL decode error: %s', $e->getMessage())],
            ));

            return null;
        }
    }

    // ── ACK protocol ─────────────────────────────────────────────────────

    private function ackCommand(RuntimeCommand $command): void
    {
        $this->emitter->emit(new RuntimeEvent(
            type: RuntimeEventTypeEnum::CommandAck->value,
            runId: $command->runId ?? '',
            seq: 0,
            payload: [
                'commandId' => $command->id,
                'commandType' => $command->type,
                'status' => 'accepted',
            ],
        ));
    }

    private function emitCommandRejected(RuntimeCommand $command, string $reason): void
    {
        $this->emitter->emit(new RuntimeEvent(
            type: RuntimeEventTypeEnum::CommandRejected->value,
            runId: $command->runId ?? '',
            seq: 0,
            payload: [
                'commandId' => $command->id,
                'commandType' => $command->type,
                'status' => 'rejected',
                'reason' => $reason,
            ],
        ));
    }

    // ── Shutdown ─────────────────────────────────────────────────────────

    /**
     * Reap orphaned messenger:consume processes on startup.
     *
     * When a previous TUI process was SIGKILL'd, the controller's onSignal
     * handler never fires, leaving consumers adopted by init (ppid=1).
     * Brokers instead stop on controller-owned stdin EOF. Never include them
     * in this session-marker scan: session IDs are not unique across projects.
     *
     * Only kills processes whose:
     *  - parent PID is 1 (truly orphaned, not owned by another controller)
     *  - UID is our non-root UID
     *  - environment contains the exact HATFIELD_SESSION_ID entry
     *  - canonical CWD matches this project
     */
    private function killOrphanedConsumers(): void
    {
        $killedPids = [];
        foreach (self::ORPHAN_CONSUMER_PATTERNS as $pattern) {
            $pgrepOutput = [];
            $pgrepStatus = 0;
            exec('pgrep -f '.escapeshellarg($pattern).' 2>/dev/null', $pgrepOutput, $pgrepStatus);
            if (0 !== $pgrepStatus || [] === $pgrepOutput) {
                continue;
            }

            foreach ($pgrepOutput as $line) {
                $pid = (int) trim($line);
                if ($pid <= 0 || isset($killedPids[$pid])) {
                    continue;
                }

                if (!$this->ownsOrphanedConsumer($pid)) {
                    continue;
                }

                $this->logger->info('Reaping orphaned session process', [
                    'component' => 'HeadlessController',
                    'event_type' => 'controller.orphan_consumer.term',
                    'pid' => $pid,
                    'ppid' => 1,
                    'pattern' => $pattern,
                    'run_id' => $this->sessionId,
                    'session_id' => $this->sessionId,
                ]);

                // Send SIGTERM, wait briefly, escalate to SIGKILL if needed.
                @posix_kill($pid, \SIGTERM);
                $killedPids[$pid] = $pid;
            }
        }

        if ([] !== $killedPids) {
            // Give the processes a moment to clean up.
            usleep(500_000);

            foreach ($killedPids as $pid) {
                // Recheck ownership before escalation; a PID alone is not identity.
                if ($this->ownsOrphanedConsumer($pid)) {
                    @posix_kill($pid, \SIGKILL);
                    $this->logger->warning('Orphaned session process did not stop gracefully, sent SIGKILL', [
                        'component' => 'HeadlessController',
                        'event_type' => 'controller.orphan_consumer.kill',
                        'pid' => $pid,
                        'run_id' => $this->sessionId,
                        'session_id' => $this->sessionId,
                    ]);
                }
            }
        }
    }

    private function ownsOrphanedConsumer(int $pid): bool
    {
        $processDir = '/proc/'.$pid;
        $uid = @fileowner($processDir);
        if (false === $uid || 0 === $uid || $uid !== posix_geteuid()) {
            return false;
        }

        $stat = @file_get_contents($processDir.'/stat');
        if (false === $stat || false === ($commEnd = strrpos($stat, ')'))) {
            return false;
        }
        // The parenthesized command may contain spaces; PPID follows the state.
        $fields = explode(' ', substr($stat, $commEnd + 2));
        if (1 !== (int) ($fields[1] ?? 0)) {
            return false;
        }

        $environment = @file_get_contents($processDir.'/environ');
        $cwd = @readlink($processDir.'/cwd');

        return false !== $environment && false !== $cwd
            && self::matchesConsumerIdentity($environment, $cwd, $this->sessionId, $this->runtimeCwd);
    }

    private static function matchesConsumerIdentity(string $environment, string $cwd, string $sessionId, string $runtimeCwd): bool
    {
        $project = realpath($runtimeCwd);

        // Exact NUL-delimited entries prevent both value and variable-name prefixes.
        return false !== $project && $cwd === $project
            && \in_array('HATFIELD_SESSION_ID='.$sessionId, explode("\0", $environment), true);
    }

    private function shutdown(?RuntimeEvent $terminal = null): void
    {
        if ($this->shuttingDown) {
            return;
        }

        $this->shuttingDown = true;

        // Terminal output and owned-process teardown share the parent's budget.
        $deadlineNanoseconds = hrtime(true) + self::SHUTDOWN_GRACE_NANOSECONDS;
        $this->emitter->shutdown($deadlineNanoseconds, $terminal);

        $this->logger->info('Controller shutting down gracefully');

        // Parent JsonlProcessAgentSessionClient stop budget is 7s. Share one
        // deadline across consumers, background jobs and broker so sequential
        // 5s+5s grace cannot outlive that parent SIGKILL.
        // Stop every consumer, including run_control, before exclusive local
        // session cleanup. Shutdown listeners no longer need a live owner reply.
        $this->consumerSupervisor->shutdownUntil($deadlineNanoseconds);

        try {
            $this->dispatcher->dispatch(new ControllerSessionShutdownEvent($this->sessionId, deadlineNanoseconds: $deadlineNanoseconds));
        } catch (\Throwable $exception) {
            $this->logger->error('Controller session shutdown lifecycle failed', [
                'component' => 'HeadlessController',
                'event_type' => 'controller.session_shutdown_lifecycle_failed',
                'session_id' => $this->sessionId,
                'exception' => $exception,
            ]);
        } finally {
            $this->brokerSupervisor->shutdownUntil($deadlineNanoseconds);
            // Release only after consumers and lifecycle listeners finish so a
            // replacement controller cannot race against cleanup.
            $this->releaseSessionOwnerLock();
            // Only the shutdown owner may stop the loop. A repeated signal
            // must leave its suspended terminal drain and cleanup runnable.
            EventLoop::getDriver()->stop();
        }
    }

    /**
     * Non-blocking process-lifetime flock for one controller per project CWD + session.
     * TTL null keeps the lock until explicit release or process death (flock auto-release).
     * Unexpected lock-store failures propagate; only a held lock returns false.
     */
    private function acquireSessionOwnerLock(): bool
    {
        $lock = $this->sessionOwnerLockFactory->createLock($this->sessionOwnerLockResource(), ttl: null, autoRelease: true);

        if (!$lock->acquire(blocking: false)) {
            $this->logger->error('Controller session already owned by another live process', [
                'component' => 'HeadlessController',
                'event_type' => 'controller.session_owner_lock_conflict',
                'session_id' => $this->sessionId,
            ]);

            return false;
        }

        $this->sessionOwnerLock = $lock;
        $this->logger->info('Controller acquired session owner lock', [
            'component' => 'HeadlessController',
            'event_type' => 'controller.session_owner_lock_acquired',
            'session_id' => $this->sessionId,
        ]);

        return true;
    }

    private function releaseSessionOwnerLock(): void
    {
        $lock = $this->sessionOwnerLock;
        $this->sessionOwnerLock = null;
        if (null === $lock) {
            return;
        }

        if ($lock->isAcquired()) {
            $lock->release();
        }
    }

    private function sessionOwnerLockResource(): string
    {
        $canonicalCwd = realpath($this->runtimeCwd);
        if (false === $canonicalCwd) {
            $canonicalCwd = $this->runtimeCwd;
        }

        return 'hatfield.controller.session.'.hash('sha256', $canonicalCwd."\0".$this->sessionId);
    }

    private function startSessionBroker(): void
    {
        $paths = SessionSqliteQueueEnv::pathsFromEnvironment($this->sessionId);
        $requiredConnections = SessionSqliteQueueBrokerTopology::requiredConnections(
            1,
            1,
        );
        $this->brokerSupervisor->start($paths, $requiredConnections);

        $advertisedPayload = $this->brokerSupervisor->advertisedMaxPayload();
        $advertisedConnections = $this->brokerSupervisor->advertisedMaxConnections();
        if (null === $advertisedPayload || null === $advertisedConnections) {
            throw new \RuntimeException(\sprintf('Session sqlite-queue broker for session "%s" became ready without advertising payload and connection budgets.', $this->sessionId));
        }
        if ($advertisedConnections < $requiredConnections) {
            throw new \RuntimeException(\sprintf('Session sqlite-queue broker for session "%s" advertised max_connections=%d below topology requirement %d.', $this->sessionId, $advertisedConnections, $requiredConnections));
        }
    }
}
