<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Controller;

use Ineersa\CodingAgent\Runtime\Exception\ZstdCodecUnavailableException;
use Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeCommand;
use Ineersa\CodingAgent\Runtime\Process\ProcessDiagnosticTailBuffer;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Symfony\Component\Process\Process;

/**
 * Manages Messenger consumer child processes for the controller.
 *
 * Launches Symfony Process-based consumers for a given role (llm and tool use
 * hatfield:messenger:consume-llm; other roles use messenger:consume),
 * supervises their health via isRunning(), restarts crashed consumers
 * with exponential backoff, and gracefully stops them on shutdown.
 *
 * Tracks each instance by a composite key: transportName#instanceId.
 *
 * Restart policy:
 * - Up to 3 restarts within a 60-second window per consumer key.
 * - After exhausting retries, the consumer is not restarted and
 *   a critical warning is logged.
 * - The restart window is sliding: if 60 seconds pass without a
 *   restart, the counter resets.
 * - An llm consumer exiting with LlmFiberConsumeCommand::EXIT_ZSTD_CODEC_UNAVAILABLE
 *   is abandoned at once: its compressed delivery is redelivered only after
 *   the 60-second reservation expires, so restarts would never reach the limit.
 *
 * Process management:
 * - Launch: creates a non-blocking Symfony Process with timeout(null) and
 *   Symfony Messenger --memory-limit for graceful worker recycling
 * - Consumers launch with native --keepalive=5 so long handlers renew the
 *   broker's 60-second lease. Failed keepalive does not stop a running
 *   handler; ownership loss remains at-least-once and still needs explicit
 *   `/repair` for interrupted sessions
 * - scheduler_default keeps native Scheduler transport behavior and omits
 *   --keepalive (that receiver is not a sqlite-queue KeepaliveReceiver)
 * - Supervision: polls isRunning() every 5s; exit code 0 is treated as
 *   normal memory-limit (or other graceful) recycle with immediate relaunch;
 *   non-zero exits use crash restart policy with exponential backoff
 * - Shutdown: SIGTERM all tracked consumers first, one shared grace deadline,
 *   then escalate survivors with Process::stop(0) (SIGKILL)
 * - stderr is drained incrementally during stdout reads; a bounded tail per
 *   consumer key is retained for abnormal-exit diagnostics (Symfony Process
 *   buffers are cleared so idle polling does not retain the full event bus
 *   history)
 *
 * App executable and runtime CWD resolution:
 * - Uses RuntimeProcessConfig to provide both the agent binary command
 *   (via AppExecutableLocator) and the canonical runtime working directory
 *   (from %app.cwd% / HATFIELD_CWD), so messenger consumers always use the
 *   correct binary and Hatfield project CWD regardless of the controller's
 *   own --cwd or the parent process CWD
 */
final class ConsumerSupervisor implements ConsumerStdoutSourceInterface
{
    /** Symfony's stock worker command; its AsCommand attribute offers no constant. */
    public const string MESSENGER_CONSUME = 'messenger:consume';

    /**
     * Every console command launch() starts. They receive the controller's tool
     * filters only through HATFIELD_TOOLS* in their environment, so these are the
     * only commands that apply inherited filters.
     */
    public const array WORKER_COMMANDS = [self::MESSENGER_CONSUME, LlmFiberConsumeCommand::NAME];

    private const int MAX_RESTARTS = 3;
    private const int RESTART_WINDOW_SECONDS = 60;
    private const int INITIAL_RESTART_DELAY_MS = 1000;

    /** Symfony Messenger graceful worker recycle threshold for controller consumers. */
    private const string CONSUMER_MEMORY_LIMIT = '256M';

    /** Native Messenger keepalive interval in seconds; must stay below the broker lease. */
    private const int CONSUMER_KEEPALIVE_SECONDS = 5;

    /** Transports that consume sqlite-queue receivers and need lease renewal. */
    private const array BROKER_KEEPALIVE_TRANSPORTS = [
        'run_control',
        'llm',
        'tool',
        'mcp',
        'extension_agent',
    ];

    /** @var array<string, Process> compositeKey => process */
    private array $consumers = [];

    /** @var array<string, int> compositeKey => restart count */
    private array $restartCounts = [];

    /** @var array<string, float> compositeKey => start of restart window (hrtime seconds) */
    private array $restartWindows = [];

    /** @var array<string, string> consumerKey => bounded stderr tail */
    private array $stderrTails = [];

    /** @var array<string, string> consumerKey => stdout of an exited consumer, not yet delivered */
    private array $exitedStdout = [];

    /** Set by shutdown() to prevent pending delay callbacks from launching new consumers. */
    private bool $shuttingDown = false;

    /**
     * Optional callback invoked when a consumer is abandoned. Receives the
     * consumer key, transport name and diagnostic so the controller can
     * surface it to the TUI.
     *
     * @var (callable(string, string, string): void)|null
     */
    private $onConsumerAbandoned;

    /**
     * Optional callback invoked after every launch of a consumer, with the transport name. A consumer launched in
     * place of one that ended is a new process, which keeps nothing the one before it held.
     *
     * @var (callable(string): void)|null
     */
    private $onConsumerLaunched;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly RuntimeProcessConfig $runtimeConfig,
        private readonly ToolFilterRuntimeConfig $toolFilterConfig,
    ) {
    }

    /**
     * Launch a consumer child process for the given transport.
     *
     * llm and tool run `hatfield:messenger:consume-llm --transport=<name>`;
     * every other transport runs stock `messenger:consume <name>`.
     *
     * $instanceId distinguishes processes of the same transport in the
     * consumer key and the tool reply slot. The controller currently launches
     * only instance 0 of each transport; restarts reuse the original id.
     */
    public function launch(string $transportName, int $instanceId = 0): void
    {
        $cwd = $this->runtimeConfig->runtimeCwd();
        $appCommand = $this->runtimeConfig->executableCommand();

        try {
            // PHP's default variables_order=GPCS leaves $_ENV empty. Inherit the
            // real process environment so consumers keep HOME and the controller's
            // HATFIELD_* sqlite-queue DSNs.
            // CLI filters live in the runtime config, not getenv(). Reapply them
            // on every launch so direct controllers and recycled workers agree.
            $currentEnv = getenv();
            $env = array_merge(\is_array($currentEnv) ? $currentEnv : $_ENV, $this->toolFilterConfig->processEnv());
            $env['HATFIELD_CONSUMER_STDOUT_EVENTS'] = '1';
            $env['HATFIELD_CONTROLLER_PID'] = (string) getmypid();

            if (\in_array($transportName, ['llm', 'tool'], true)) {
                // Same-process Fiber capacity replaces execution process pools.
                // Stock messenger:consume --concurrency still spawns Amp children.
                $command = [
                    ...$appCommand,
                    LlmFiberConsumeCommand::NAME,
                    '--transport='.$transportName,
                    '--no-interaction',
                    '--memory-limit='.self::CONSUMER_MEMORY_LIMIT,
                ];
            } else {
                $command = [
                    ...$appCommand,
                    self::MESSENGER_CONSUME,
                    $transportName,
                    '--no-interaction',
                    '--memory-limit='.self::CONSUMER_MEMORY_LIMIT,
                ];
            }
            if (\in_array($transportName, self::BROKER_KEEPALIVE_TRANSPORTS, true)) {
                // Omit --sleep so sqlite-queue native WAIT notifications wake idle workers.
                $command[] = '--keepalive='.self::CONSUMER_KEEPALIVE_SECONDS;
            }

            $process = new Process(
                $command,
                cwd: $cwd,
                env: $env,
                timeout: null,
            );

            $process->start();
        } catch (\Throwable $e) {
            // Consumer launch failure is terminal — the controller
            // cannot process any work without its consumers. Throw
            // so the process fails loudly. This prevents the
            // "controller ready but nothing works" hang.
            throw new \RuntimeException(\sprintf('Failed to launch messenger consumer for transport "%s" instance %d: %s', $transportName, $instanceId, $e->getMessage()), previous: $e);
        }

        $key = $this->consumerKey($transportName, $instanceId);
        $this->consumers[$key] = $process;

        $this->logger->info('Launched messenger consumer', [
            'transport' => $transportName,
            'instance' => $instanceId,
            'key' => $key,
            'pid' => $process->getPid(),
        ]);

        // Told once the launch is complete, so that whatever a process keeps again is sent after it can receive it.
        if (null !== $this->onConsumerLaunched) {
            ($this->onConsumerLaunched)($transportName);
        }
    }

    /**
     * @return iterable<string, string>
     */
    public function readIncrementalStdoutByConsumer(): iterable
    {
        // Older than anything the replacement under the same key wrote.
        foreach ($this->exitedStdout as $key => $chunk) {
            unset($this->exitedStdout[$key]);
            yield $key => $chunk;
        }

        // An exited process still holds what it wrote last; supervise() forgets it later.
        foreach ($this->consumers as $key => $process) {
            $this->drainAndClearStderr($key, $process);

            $chunk = $this->drainStdout($process);
            if ('' !== $chunk) {
                yield $key => $chunk;
            }
        }
    }

    /**
     * Check consumer child process health.
     */
    public function supervise(): void
    {
        foreach ($this->consumers as $key => $process) {
            if ($process->isRunning()) {
                continue;
            }

            $exitCode = $process->getExitCode();
            $this->drainAndClearStderr($key, $process);
            // The newline ends a line the process left unfinished, also one already
            // read, so it cannot join the first line of the replacement.
            $this->exitedStdout[$key] = ($this->exitedStdout[$key] ?? '').$this->drainStdout($process)."\n";
            $stderr = $this->stderrTails[$key] ?? '';
            if ('' === $stderr) {
                $stderr = $process->getErrorOutput();
            }

            $transportName = $this->extractTransportName($key);
            $instanceId = $this->extractInstanceId($key);

            unset($this->stderrTails[$key]);
            unset($this->consumers[$key]);

            if ('llm' === $transportName && LlmFiberConsumeCommand::EXIT_ZSTD_CODEC_UNAVAILABLE === $exitCode) {
                $this->logger->critical('LLM consumer stopped: zstd codec unavailable', [
                    'component' => 'ConsumerSupervisor',
                    'event_type' => 'consumer.zstd_codec_unavailable',
                    'key' => $key,
                    'transport' => $transportName,
                    'pid' => $process->getPid(),
                    'exit_code' => $exitCode,
                    'error' => ZstdCodecUnavailableException::MESSAGE,
                    'stderr' => '' !== $stderr ? $stderr : null,
                ]);
                // A restart would claim the same compressed delivery again once its reservation expires.
                unset($this->restartCounts[$key], $this->restartWindows[$key]);
                $this->abandon($key, $transportName, \sprintf('LLM consumer stopped: transport=%s key=%s. %s', $transportName, $key, ZstdCodecUnavailableException::MESSAGE));

                continue;
            }

            if (0 === $exitCode) {
                $this->logger->info('Consumer process exited gracefully, recycling', [
                    'component' => 'ConsumerSupervisor',
                    'event_type' => 'consumer.graceful_recycle',
                    'key' => $key,
                    'transport' => $transportName,
                    'instance' => $instanceId,
                    'pid' => $process->getPid(),
                    'exit_code' => $exitCode,
                    'stderr' => '' !== $stderr ? $stderr : null,
                ]);

                unset($this->restartCounts[$key], $this->restartWindows[$key]);

                if (!$this->shuttingDown) {
                    $this->launch($transportName, $instanceId);
                }

                continue;
            }

            $this->logger->warning('Consumer process exited unexpectedly', [
                'component' => 'ConsumerSupervisor',
                'event_type' => 'consumer.abnormal_exit',
                'key' => $key,
                'transport' => $transportName,
                'pid' => $process->getPid(),
                'exit_code' => $exitCode,
                'stderr' => '' !== $stderr ? $stderr : null,
            ]);

            $this->attemptRestart($key);
        }
    }

    /**
     * Gracefully stop all tracked messenger consumer processes against an
     * absolute shared deadline.
     *
     * This is for controller/runtime shutdown only (e.g. when the user
     * exits the agent or the controller process is stopping). It is NOT
     * part of run cancellation — individual tool workers self-terminate
     * via their own cancellation token polling.
     *
     * Two-phase shutdown under ONE shared grace deadline:
     * 1) SIGTERM every currently running tracked Process first (no wait),
     * 2) poll until all exit or the shared deadline elapses,
     * 3) escalate only remaining tracked children with Process::stop(0).
     *
     * Controllers that also stop the session broker must share one deadline so
     * sequential consumer+broker grace cannot exceed the parent stop budget.
     * Sequential Process::stop(grace) per child would delay the last consumer
     * by N×grace and orphan the tail of a large pool under parent timeout.
     *
     * @param int $deadlineNanoseconds hrtime(true) value
     */
    public function shutdownUntil(int $deadlineNanoseconds): void
    {
        $this->shuttingDown = true;

        $stopping = $this->consumers;
        if ([] === $stopping) {
            return;
        }

        $remaining = max(0, $deadlineNanoseconds - hrtime(true)) / 1_000_000_000;
        $this->logger->info('Shutting down messenger consumers (controller stopping)', [
            'component' => 'ConsumerSupervisor',
            'event_type' => 'consumer.shutdown_begin',
            'count' => \count($this->consumers),
            'grace_seconds' => $remaining,
        ]);

        // Phase 1: signal every running tracked child before any wait.
        foreach ($stopping as $key => $process) {
            if (!$process->isRunning()) {
                continue;
            }

            try {
                $process->signal(\SIGTERM);
            } catch (\Throwable $e) {
                // Process may have exited between isRunning() and signal(); keep going.
                $this->logger->info('Messenger consumer already gone during SIGTERM', [
                    'component' => 'ConsumerSupervisor',
                    'event_type' => 'consumer.shutdown_signal_race',
                    'key' => $key,
                    'pid' => $process->getPid(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Phase 2: one shared grace deadline for the whole tracked set.
        while (hrtime(true) < $deadlineNanoseconds) {
            $anyRunning = false;
            foreach ($stopping as $process) {
                if ($process->isRunning()) {
                    $anyRunning = true;
                    break;
                }
            }
            if (!$anyRunning) {
                break;
            }
            usleep(50_000);
        }

        // Phase 3: escalate only survivors (Process::stop(0) => immediate SIGKILL path).
        foreach ($stopping as $key => $process) {
            if (!$process->isRunning()) {
                continue;
            }

            $pid = $process->getPid();
            $process->stop(0);
            // stop(0) is best-effort; log that this key needed escalation after shared grace.
            $this->logger->warning('Messenger consumer escalated after shared grace via stop(0)', [
                'component' => 'ConsumerSupervisor',
                'event_type' => 'consumer.shutdown_escalated',
                'key' => $key,
                'pid' => $pid,
            ]);
        }

        foreach ($stopping as $process) {
            if ($process->isRunning()) {
                throw new \RuntimeException('Cannot clean native executions while a tracked consumer is still running.');
            }
        }

        $this->logger->info('Messenger consumer shutdown complete', [
            'component' => 'ConsumerSupervisor',
            'event_type' => 'consumer.shutdown_complete',
            'count' => \count($this->consumers),
        ]);

        foreach ($stopping as $key => $process) {
            unset($this->consumers[$key]);
        }
    }

    /**
     * Set a callback that is invoked when a consumer is abandoned: after the
     * restart limit is reached, or at once when an llm consumer reports that
     * this runtime cannot decode its zstd-compressed queue. The callback
     * receives the consumer key, transport name and the diagnostic to emit.
     *
     * @param callable(string, string, string): void $callback
     */
    public function onConsumerAbandoned(callable $callback): void
    {
        $this->onConsumerAbandoned = $callback;
    }

    /**
     * Set a callback that is invoked after every launch of a consumer, with the transport name: the first launch
     * and each one made in place of a consumer that ended. The controller keeps what a new process needs again.
     *
     * @param callable(string): void $callback
     */
    public function onConsumerLaunched(callable $callback): void
    {
        $this->onConsumerLaunched = $callback;
    }

    /**
     * Notify the controller so it can surface a diagnostic to the TUI
     * instead of leaving the user staring at "Working..." forever.
     */
    private function abandon(string $key, string $transportName, string $error): void
    {
        if (null !== $this->onConsumerAbandoned) {
            ($this->onConsumerAbandoned)($key, $transportName, $error);
        }
    }

    private function drainStdout(Process $process): string
    {
        $chunk = $process->getIncrementalOutput();
        // ConsumerStdoutPoller owns partial-line buffering; drop Symfony's
        // cumulative stdout so idle polling does not retain the full bus.
        // Clear before handing the chunk out: the reader may suspend, and a
        // status check meanwhile can append output that a later clear would drop.
        $process->clearOutput();

        return $chunk;
    }

    private function drainAndClearStderr(string $key, Process $process): void
    {
        $chunk = $process->getIncrementalErrorOutput();
        if ('' !== $chunk) {
            $this->appendStderrTail($key, $chunk);
        }

        $process->clearErrorOutput();
    }

    private function appendStderrTail(string $key, string $chunk): void
    {
        $this->stderrTails[$key] = ProcessDiagnosticTailBuffer::append($this->stderrTails[$key] ?? '', $chunk);
    }

    /**
     * Try to restart a crashed consumer, respecting the restart policy.
     *
     * Uses Revolt EventLoop::delay() instead of usleep() so the event loop
     * remains responsive during backoff (stdin commands, LLM stdout polling,
     * event drain, and signal handling continue to work).
     */
    private function attemptRestart(string $key): void
    {
        $transportName = $this->extractTransportName($key);
        $instanceId = $this->extractInstanceId($key);

        $now = hrtime(true) / 1_000_000_000;

        // Check if restart window has expired — reset counter.
        if (isset($this->restartWindows[$key])) {
            $elapsed = $now - $this->restartWindows[$key];
            if ($elapsed > self::RESTART_WINDOW_SECONDS) {
                $this->restartCounts[$key] = 0;
                unset($this->restartWindows[$key]);
            }
        }

        $count = $this->restartCounts[$key] ?? 0;

        if ($count >= self::MAX_RESTARTS) {
            $this->logger->critical('Consumer restart limit reached, not restarting', [
                'key' => $key,
                'transport' => $transportName,
                'max_restarts' => self::MAX_RESTARTS,
                'window_seconds' => self::RESTART_WINDOW_SECONDS,
            ]);

            $this->abandon($key, $transportName, \sprintf(
                'Consumer abandoned after restart limit: transport=%s key=%s. Some agent capabilities may be unavailable.',
                $transportName,
                $key,
            ));

            return;
        }

        // Start restart window on first restart.
        if (!isset($this->restartWindows[$key])) {
            $this->restartWindows[$key] = $now;
        }

        $this->restartCounts[$key] = $count + 1;

        // Exponential backoff: 1s, 2s, 4s
        $delayMs = self::INITIAL_RESTART_DELAY_MS * (2 ** $count);

        $this->logger->info('Restarting consumer with backoff', [
            'key' => $key,
            'transport' => $transportName,
            'instance' => $instanceId,
            'restart_attempt' => $count + 1,
            'max_restarts' => self::MAX_RESTARTS,
            'delay_ms' => $delayMs,
        ]);

        // Non-blocking delay: schedule the launch after backoff without
        // blocking the event loop.
        EventLoop::delay($delayMs / 1000, function () use ($transportName, $instanceId): void {
            if ($this->shuttingDown) {
                return;
            }

            // Re-check restart window hasn't expired while waiting.
            if (isset($this->restartWindows[$this->consumerKey($transportName, $instanceId)])) {
                $this->launch($transportName, $instanceId);
            }
        });
    }

    /**
     * Build a composite key for a consumer instance.
     */
    private function consumerKey(string $transportName, int $instanceId): string
    {
        if (str_contains($transportName, '#')) {
            throw new \InvalidArgumentException('Messenger transport names used by ConsumerSupervisor may not contain "#".');
        }

        return \sprintf('%s#%d', $transportName, $instanceId);
    }

    /**
     * Extract the transport name from a composite key.
     */
    private function extractTransportName(string $key): string
    {
        $separatorPos = strrpos($key, '#');

        if (false === $separatorPos) {
            return $key;
        }

        return substr($key, 0, $separatorPos);
    }

    /**
     * Extract the instance ID from a composite key.
     */
    private function extractInstanceId(string $key): int
    {
        $separatorPos = strrpos($key, '#');

        if (false === $separatorPos) {
            return 0;
        }

        return (int) substr($key, $separatorPos + 1);
    }
}
