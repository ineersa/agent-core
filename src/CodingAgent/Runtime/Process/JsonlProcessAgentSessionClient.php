<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Runtime\Process;

use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\CodingAgent\Agent\Execution\Subagent\Batch\Deferred\ChildInvocationBackgroundService;
use Ineersa\CodingAgent\Extension\Session\ExtensionSessionEventPublisher;
use Ineersa\CodingAgent\PromptTemplate\PromptTemplatesRuntimeConfig;
use Ineersa\CodingAgent\Runtime\BackgroundWorkSnapshotProvider;
use Ineersa\CodingAgent\Runtime\Contract\AgentSessionClient;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BackgroundWorkSnapshotDTO;
use Ineersa\CodingAgent\Runtime\Contract\DTO\BashBackgroundCandidateDTO;
use Ineersa\CodingAgent\Runtime\Contract\RepairResult;
use Ineersa\CodingAgent\Runtime\Contract\RunHandle;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeTransportException;
use Ineersa\CodingAgent\Runtime\Contract\StartRunRequest;
use Ineersa\CodingAgent\Runtime\Contract\UserCommand;
use Ineersa\CodingAgent\Runtime\Contract\UserCommandTypeEnum;
use Ineersa\CodingAgent\Runtime\Exception\BackgroundProcessUnavailableException;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueEnv;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueuePaths;
use Ineersa\CodingAgent\Runtime\Protocol\JsonlCodec;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeCommand;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEvent;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Session\Bootstrap\SessionBootstrapDescriptorDTO;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Session\Repair\RepairResultNormalizer;
use Ineersa\CodingAgent\Tool\BackgroundProcessManager;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Psr\Log\LoggerInterface;

/**
 * Process-isolated implementation of AgentSessionClient.
 *
 * Spawns `agent --controller` through RuntimeProcessConfig::executableCommand()
 * (source, PHAR, or native executable) and communicates via JSONL over
 * long-lived stdin/stdout pipes. Symfony Process intentionally is not used for
 * this parent/child control channel: Process input is designed for finite input
 * known before start(), and its pipe implementation closes stdin when the input
 * iterator is initially empty. The controller protocol needs write-after-start,
 * so this class owns proc_open() pipes directly.
 *
 * The controller process launches its Messenger consumer subprocesses
 * (run_control, llm, tool, mcp, scheduler_default, and optionally
 * extension_agent) through ConsumerSupervisor, enabling fully async execution.
 * Stderr is reserved for logs/debug output and is included in transport
 * failure exceptions.
 *
 * A dead controller is restarted with rate limiting (MAX_RESTARTS per
 * RESTART_WINDOW).
 *
 * @todo Implement reconnection to a running controller and heartbeat detection.
 */
final class JsonlProcessAgentSessionClient implements AgentSessionClient
{
    /** Max controller restarts per sliding window before giving up. */
    private const int MAX_RESTARTS = 3;

    /** Sliding window in seconds for restart rate-limiting. */
    private const float RESTART_WINDOW = 60.0;

    /**
     * SIGTERM→SIGKILL grace for the controller subprocess on every stop path.
     *
     * Must exceed ConsumerSupervisor's default 5s shared consumer grace so the
     * parent never kills the controller before consumers finish TERM/escalate.
     */
    private const float CONTROLLER_STOP_GRACE_SECONDS = 7.0;
    private const int EVENT_BUFFER_WARNING_THRESHOLD = 1000;
    /** Advisory compact tail size at which capacity diagnostics are emitted (not a hard eviction cap). */
    private const int EVENT_BUFFER_CAPACITY_LOG_THRESHOLD = 10000;
    /** Minimum seconds between repeated watermark warnings while above threshold. */
    private const int EVENT_BUFFER_WATERMARK_LOG_INTERVAL_SECONDS = 60;
    /** @var resource|null */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $stdoutBuffer = '';
    private string $stderrBuffer = '';
    private ?string $bootstrapCommandId = null;
    private ?SessionBootstrapDescriptorDTO $bootstrapDescriptor = null;
    private bool $bootstrapEnded = false;
    private bool $bootstrapAcknowledged = false;
    private string $suffixBuffer = '';
    private int $suffixSequence = 0;
    private int $suffixIndex = 0;
    private int $suffixCursor = 0;

    private RuntimeEventPerRunCompactBuffer $compactEventBuffer;

    /** @var array<string, true> */
    private array $observedChildRunIds = [];

    private bool $eventBufferWatermarkActive = false;

    private ?float $eventBufferWatermarkLastLoggedAt = null;

    private bool $eventBufferCapacityActive = false;

    private ?float $eventBufferCapacityLastLoggedAt = null;

    /**
     * The most recently active run ID tracked across start/resume/send/cancel.
     * Used to auto-resume a run after the controller process is restarted.
     */
    private ?string $activeRunId = null;

    /**
     * Session-scoped identifier (the full run ID).
     * Selects the session-owned broker database so that cross-session
     * message stealing cannot occur. One session per
     * Hatfield instance — session_id === run_id per AGENTS.md.
     */
    private ?string $sessionId = null;

    /**
     * Session root run id (session_id === run_id). Retained across child live-view polls so
     * parent durable events stay buffered while activeRunId targets a selected child.
     */
    private ?string $primaryRunId = null;

    // Local identity changes survive discarded dead-pipe packets. Keep only
    // the first unconsumed predecessor and the latest replacement identity.
    private ?RuntimeEvent $pendingSessionRestoring = null;

    // Started sessions have no bootstrap ID; failed replacement startup must
    // retain their resume obligation independently of identity publication.
    private bool $recoveryPending = false;

    // A controller-declared session failure is not a crash. Retain its wire
    // diagnostic outside per-run compaction until an explicit lifecycle reset.
    private ?RuntimeEvent $fatalProtocolError = null;

    /**
     * Whether ensureProcessRunning() auto-resumed the active run during
     * this restart cycle. Used to prevent duplicate resume commands when
     * resume() is called after a transparent restart.
     */
    private bool $autoResumed = false;

    /**
     * The MCP servers the client gave the session, in the shape of configured ones. No file of Hatfield's keeps
     * them: the controller is given them as the session starts or attaches, and again when this client replaces a
     * controller that died, so that the session does not lose their tools.
     *
     * @var list<array<string, mixed>>
     */
    private array $clientMcpServers = [];

    /**
     * Whether runtime.ready has been received from the current controller
     * process. Reset on spawnProcess(). Prevents waitForRuntimeReady()
     * from blocking after the first call consumes the single ready event.
     */
    private bool $runtimeReadyReceived = false;

    /**
     * Session ID that the currently running controller process was
     * spawned with. When start() or resume() sets a different
     * sessionId, ensureProcessRunning() must restart the process so
     * the controller and its consumer subprocesses use the correct
     * session-owned broker.
     */
    private ?string $processSessionId = null;

    /**
     * Timestamps of recent controller restarts for rate-limiting.
     *
     * @var array<int, float>
     */
    private array $restartTimestamps = [];

    // Extension events are live only: an attach publishes nothing before its
    // session.ready, so bootstrap catch-up is never replayed to extensions.
    private bool $extensionEventsLive = false;

    public function __construct(
        private readonly RuntimeProcessConfig $runtimeConfig,
        private readonly PromptTemplatesRuntimeConfig $promptTemplatesConfig,
        private readonly ToolFilterRuntimeConfig $toolFilterConfig,
        private readonly LoggerInterface $logger,
        private readonly HatfieldSessionStore $sessionStore,
        private readonly BackgroundProcessManager $backgroundProcesses,
        private readonly ChildInvocationBackgroundService $childBackground,
        private readonly BackgroundWorkSnapshotProvider $backgroundWork,
        private readonly ExtensionSessionEventPublisher $extensionEvents,
    ) {
        $this->compactEventBuffer = new RuntimeEventPerRunCompactBuffer();
        $this->eventBufferWatermarkActive = false;
        $this->eventBufferWatermarkLastLoggedAt = null;
    }

    public function __destruct()
    {
        $this->stopProcess();
    }

    public function foregroundChildren(string $runId): array
    {
        return $this->childBackground->candidates($runId);
    }

    /** @param list<string> $observedChildRunIds */
    public function backgroundWork(string $rootRunId, ?int $observedProcessId = null, array $observedChildRunIds = [], bool $includeChildHistory = false): BackgroundWorkSnapshotDTO
    {
        return $this->backgroundWork->snapshot($rootRunId, $observedProcessId, $observedChildRunIds, $includeChildHistory);
    }

    public function foregroundBash(string $runId): array
    {
        return array_map(
            static fn ($process): BashBackgroundCandidateDTO => new BashBackgroundCandidateDTO($process->id, (string) $process->toolCallId, $process->pid),
            $this->backgroundProcesses->foregroundTools($runId),
        );
    }

    public function stopBackgroundProcess(string $runId, int $recordId): bool
    {
        if ('' === $runId || $recordId <= 0) {
            throw new BackgroundProcessUnavailableException('Background process is no longer available in this session.');
        }

        $this->assertSessionNotFailed();
        if (!$this->isProcessRunning()) {
            throw new BackgroundProcessUnavailableException('Controller unavailable; background process was not stopped.');
        }
        $this->waitForRuntimeReady();
        $command = new RuntimeCommand(uniqid('cmd_', true), 'stop_bash', $runId, ['record_id' => $recordId]);
        // A transport failure is an unknown outcome, not permission to restart
        // the session and repeat native signalling against another controller.
        $this->writeCommand($command);

        return $this->waitForBackgroundStopResult($command);
    }

    /**
     * Synchronously stop the controller subprocess and its consumer tree.
     *
     * Used by /reload before process re-bootstrap and by InteractiveMode
     * before /new drafts or /resume attach: the SIGTERM → grace → SIGKILL
     * sequence in {@see stopProcess()} releases session resources (queue
     * leases, locks), and {@see resetSessionBoundaryState()} drops client-
     * local buffers so old subagent progress cannot survive the boundary.
     */
    public function shutdown(): void
    {
        $this->stopProcess();
        $this->resetSessionBoundaryState();
    }

    public function start(StartRunRequest $request): RunHandle
    {
        if (null !== $this->fatalProtocolError) {
            $this->shutdown();
        }
        // New run — clear stale state from any previous run or crash.
        $this->recoveryPending = false;
        $this->pendingSessionRestoring = null;
        $this->activeRunId = null;
        $this->primaryRunId = null;
        $this->observedChildRunIds = [];
        $this->autoResumed = false;
        $this->bootstrapCommandId = null;
        $this->bootstrapDescriptor = null;
        $this->bootstrapEnded = false;
        $this->resetSuffix();

        // Allocate anonymous starts before choosing the broker DB. Startup and
        // recovery must share the canonical DB-issued session_id === run_id.
        $runId = '' !== $request->runId ? $request->runId : $this->sessionStore->createSession($request->prompt);
        $this->sessionId = $runId;
        $this->activeRunId = $runId;
        $this->primaryRunId = $runId;
        if ($this->selectForExtensions($runId, false)) {
            if (null !== $request->localPromptText) {
                $this->extensionEvents->promptSubmitted($runId, $request->localPromptText);
            }
            $this->extensionEventsLive = true;
        }

        $this->ensureProcessRunning();

        try {
            $this->waitForRuntimeReady();
        } catch (\RuntimeException $e) {
            // Clean up orphaned controller and consumer processes before
            // propagating the error (issue #183).  Without this, a failed
            // shell-command follow-up start() leaves the controller and
            // all messenger:consume grandchildren orphaned.
            $this->logger->warning('start: stopping process after runtime.ready timeout', [
                'component' => 'JsonlProcessAgentSessionClient',
                'event_type' => 'start_process_cleanup',
                'session_id' => $this->sessionId ?? '',
                'run_id' => $runId,
                'error' => $e->getMessage(),
            ]);
            $this->stopProcess();

            throw $e;
        }

        // The servers of the session are the ones this run was given, never those of the run before it.
        $this->clientMcpServers = $request->mcpServers;
        $payload = array_filter([
            'prompt' => $request->prompt,
            'cwd' => $request->cwd,
            'options' => $request->options,
            'model' => $request->model,
            'reasoning' => $request->reasoning,
        ], static fn (mixed $v) => null !== $v);
        if ([] !== $this->clientMcpServers) {
            // A run that was given none sends the command as it always did.
            $payload['mcp_servers'] = $this->clientMcpServers;
        }

        $cmd = new RuntimeCommand(
            id: uniqid('cmd_', true),
            type: 'start_run',
            runId: $runId,
            payload: $payload,
        );

        $this->writeCommand($cmd);

        // Read events until run_started arrives.
        $timeout = 15.0;
        $deadlineNanoseconds = hrtime(true) + (int) ($timeout * 1_000_000_000);

        try {
            while (hrtime(true) < $deadlineNanoseconds) {
                $foundStarted = false;

                foreach ($this->readEventBatch() as $event) {
                    if ('run.started' === $event->type || 'run_started' === $event->type) {
                        $this->activeRunId = $event->runId;
                        if ('' !== $event->runId) {
                            $this->primaryRunId = $event->runId;
                            $this->sessionId = $event->runId;
                        }
                        $foundStarted = true;

                        continue;
                    }

                    if ('runtime.ready' === $event->type || 'command.ack' === $event->type) {
                        continue;
                    }

                    // Buffer non-matching events so the poller can consume them later.
                    $this->bufferEvent($event, 'read_events');
                }

                $this->assertSessionNotFailed();
                if ($foundStarted) {
                    return new RunHandle(runId: $this->activeRunId, status: 'running');
                }

                $this->assertProcessStillRunning('waiting for run_started');

                // No events yet — brief sleep to avoid busy-wait.
                usleep(10_000);
            }
        } catch (\RuntimeException $e) {
            // The assertProcessStillRunning() call throws when the controller
            // exits prematurely.  Clean up orphaned processes before propagating
            // (issue #183).
            $this->logger->warning('start: stopping process after controller exit during run_started wait', [
                'component' => 'JsonlProcessAgentSessionClient',
                'event_type' => 'start_process_cleanup',
                'session_id' => $this->sessionId ?? '',
                'run_id' => $runId,
                'error' => $e->getMessage(),
            ]);
            $this->stopProcess();

            throw $e;
        }

        // Timeout reached — clean up before propagating.
        $this->logger->warning('start: stopping process after run_started timeout', [
            'component' => 'JsonlProcessAgentSessionClient',
            'event_type' => 'start_process_cleanup',
            'session_id' => $this->sessionId ?? '',
            'run_id' => $runId,
            'timeout_seconds' => $timeout,
        ]);
        $this->stopProcess();

        throw new RuntimeTransportException('Agent process did not emit run_started event within '.$timeout.'s'."\n".$this->diagnosticOutput());
    }

    /**
     * @param list<array<string, mixed>> $clientMcpServers The MCP servers a front-end gave the session, in the shape of configured ones
     */
    public function attach(string $runId, ?string $clientSystemPrompt = null, array $clientMcpServers = []): RunHandle
    {
        if (null !== $this->fatalProtocolError) {
            $this->shutdown();
        }
        $this->recoveryPending = false;
        $this->pendingSessionRestoring = null;
        $this->bootstrapCommandId = null;
        $this->bootstrapDescriptor = null;
        $this->bootstrapEnded = false;
        $this->resetSuffix();
        // Reset stale flags from prior sessions / crash-recovery cycles.
        // ensureProcessRunning() may have set autoResumed for a different
        // session during events()/send()/cancel(); only an auto-resume
        // triggered by THIS attach() call should suppress the write below.
        // Mirrors start() which also resets these before a new run.
        $this->autoResumed = false;
        $this->observedChildRunIds = [];

        // runId is the session ID — select its broker before spawning the controller.
        $this->sessionId = $runId;
        $this->activeRunId = $runId;
        $this->primaryRunId = $runId;
        $this->selectForExtensions($runId, true);
        $this->extensionEventsLive = false;
        // Before the process is made sure of: a controller found gone is replaced and resumes this run itself.
        $this->clientMcpServers = $clientMcpServers;
        $this->ensureProcessRunning();

        // Symmetric with start(): wait for runtime.ready before sending
        // commands, so the controller and its consumer subprocesses have
        // booted and the event loop is accepting input.  If the process
        // was already running (no restart), runtimeReadyReceived is still
        // true from the prior start() / crash-recovery resume, so this is
        // a near-instant no-op.
        $this->waitForRuntimeReady();

        if (null !== $clientSystemPrompt) {
            // Once this client's controller owns the session, and before the session is attached: a controller
            // reports ready only after it took the lock of the session, and leaves without it when another live
            // process holds that lock. The controller reads the row when it attaches and builds the system message.
            $this->sessionStore->updateMetadata($runId, ['client_system_prompt' => $clientSystemPrompt]);
        }

        // If ensureProcessRunning() auto-resumed the run after a restart,
        // skip the explicit resume write to avoid sending a duplicate command.
        if ($this->autoResumed) {
            $this->autoResumed = false;
            // Returning the handle delivers this identity directly to the caller.
            $this->pendingSessionRestoring = null;

            return new RunHandle(runId: $runId, status: 'bootstrapping', bootstrapRequestId: $this->bootstrapCommandId);
        }

        $cmd = new RuntimeCommand(
            id: uniqid('cmd_', true),
            type: 'resume',
            runId: $runId,
            payload: [] !== $this->clientMcpServers ? ['mcp_servers' => $this->clientMcpServers] : [],
        );

        $this->bootstrapCommandId = $cmd->id;
        $this->bootstrapDescriptor = null;
        $this->bootstrapEnded = false;
        $this->writeCommandWithRetry($cmd);

        // A recovered attach also delivers its surviving identity in the handle.
        $this->pendingSessionRestoring = null;

        return new RunHandle(runId: $runId, status: 'bootstrapping', bootstrapRequestId: $this->bootstrapCommandId);
    }

    /** @param array<string, mixed> $cut */
    public function acknowledgeBootstrap(array $cut): void
    {
        $descriptor = SessionBootstrapDescriptorDTO::fromArray($cut);
        if (!$this->bootstrapEnded || null === $this->bootstrapDescriptor || $descriptor->toArray() !== $this->bootstrapDescriptor->toArray()) {
            throw new RuntimeTransportException('Bootstrap acknowledgement is stale or incomplete.');
        }
        $this->writeCommand(new RuntimeCommand(uniqid('cmd_', true), 'bootstrap.applied', $descriptor->runId, $descriptor->toArray()));
        $this->bootstrapEnded = false;
        $this->bootstrapAcknowledged = true;
    }

    public function cancelBootstrap(string $runId): void
    {
        if (null !== $this->process && $this->isProcessRunning()) {
            $this->writeCommand(new RuntimeCommand(uniqid('cmd_', true), 'bootstrap.cancel', $runId));
        }
        $this->pendingSessionRestoring = null;
        $this->bootstrapDescriptor = null;
        $this->bootstrapCommandId = null;
        $this->bootstrapEnded = false;
        $this->resetSuffix();
    }

    public function send(string $runId, UserCommand $command): void
    {
        $this->activeRunId = $runId;
        $this->ensureProcessRunning();

        $type = match ($command->type) {
            UserCommandTypeEnum::Steer, UserCommandTypeEnum::Message => 'user_message',
            UserCommandTypeEnum::Cancel => throw new \InvalidArgumentException(\sprintf('Unknown command type: "%s"', $command->type->value)),
            default => $command->type->value,
        };

        $payload = match ($command->type) {
            UserCommandTypeEnum::BackgroundBash, UserCommandTypeEnum::BackgroundChild => $command->payload,
            UserCommandTypeEnum::ShellCommand => ['text' => $command->text],
            UserCommandTypeEnum::SelectHistoryTurn => array_filter([
                'turn_no' => $command->payload['turn_no'] ?? null,
                'role' => $command->payload['role'] ?? null,
            ], static fn (mixed $v): bool => null !== $v),
            default => array_filter([
                'text' => $command->text,
                'question_id' => $command->payload['question_id'] ?? null,
                'answer' => $command->payload['answer'] ?? null,
                'metadata' => $command->payload['metadata'] ?? null,
            ], static fn (mixed $v): bool => null !== $v),
        };

        $cmd = new RuntimeCommand(
            id: uniqid('cmd_', true),
            type: $type,
            runId: $runId,
            payload: $payload,
        );

        $this->writeCommandWithRetry($cmd);
    }

    public function events(string $runId, int $afterSeq = 0): iterable
    {
        // The controller emitter already forwards only canonical events newer
        // than its acknowledged cursor. JSONL buffering remains authoritative
        // here, so this transport intentionally does not filter by $afterSeq.
        $this->activeRunId = $runId;

        // Transparently restart the controller process if it died.
        $this->ensureProcessRunning();

        // Decode the whole read before yielding: callers may abandon an events()
        // generator mid-batch, but a fatal outcome must already fence recovery.
        $events = null === $this->fatalProtocolError ? $this->readEventBatch() : [];
        if (null !== $this->fatalProtocolError) {
            // Session-wide failure is visible from parent and child polls alike.
            yield $this->fatalProtocolError;

            return;
        }

        if (null !== $this->pendingSessionRestoring && $this->pendingSessionRestoring->runId === $runId) {
            $restoring = $this->pendingSessionRestoring;
            $this->pendingSessionRestoring = null;
            yield $restoring;
        }

        // Drain buffered events for this run only; other run IDs stay partitioned.
        foreach ($this->drainBufferedEventsForRun($runId) as $event) {
            yield $event;
        }

        // Read new events from the process.
        foreach ($events as $event) {
            if ($event->runId === $runId) {
                yield $event;
            } else {
                // Child live view polls a different runId on the same JSONL pipe.
                // Buffer per run ID so the next events($otherRunId) call can consume them.
                $this->bufferEvent($event, 'read_events');
            }
        }
    }

    public function beginObservingChildRun(string $childRunId): void
    {
        $childRunId = trim($childRunId);
        if ('' === $childRunId) {
            return;
        }

        $this->observedChildRunIds[$childRunId] = true;
    }

    public function endObservingChildRun(string $childRunId): void
    {
        $childRunId = trim($childRunId);
        if ('' === $childRunId) {
            return;
        }

        unset($this->observedChildRunIds[$childRunId]);
        $this->compactEventBuffer->releaseObservationRetention($childRunId);
        $this->syncWatermarkStateAfterBufferMutation();
    }

    public function cancel(string $runId): void
    {
        $this->activeRunId = $runId;
        $this->ensureProcessRunning();

        $cmd = new RuntimeCommand(
            id: uniqid('cmd_', true),
            type: UserCommandTypeEnum::Cancel->value,
            runId: $runId,
        );

        $this->writeCommandWithRetry($cmd);
    }

    public function compact(string $runId, ?string $customInstructions = null): void
    {
        $this->activeRunId = $runId;
        $this->ensureProcessRunning();

        $payload = array_filter([
            'custom_instructions' => $customInstructions,
        ], static fn (mixed $v): bool => null !== $v);

        $cmd = new RuntimeCommand(
            id: uniqid('cmd_', true),
            type: 'compact',
            runId: $runId,
            payload: $payload,
        );

        $this->writeCommandWithRetry($cmd);
    }

    public function repair(string $runId, bool $apply = true): RepairResult
    {
        if ('' === $runId) {
            throw new \InvalidArgumentException('repair requires a non-empty runId.');
        }

        $this->activeRunId = $runId;
        $this->sessionId = $runId;
        $this->primaryRunId = $runId;
        $this->ensureProcessRunning();
        $this->waitForRuntimeReady();

        $commandId = uniqid('cmd_', true);
        $cmd = new RuntimeCommand(
            id: $commandId,
            type: 'repair',
            runId: $runId,
            payload: ['apply' => $apply],
        );

        $this->writeCommandWithRetry($cmd);

        return $this->waitForRepairResult($commandId, $runId);
    }

    public function refreshMcpCatalog(string $runId, ?string $serverName = null): void
    {
        if ('' === $runId) {
            throw new \InvalidArgumentException('refreshMcpCatalog requires a non-empty runId.');
        }

        $this->activeRunId = $runId;
        $this->ensureProcessRunning();

        $cmd = new RuntimeCommand(
            id: uniqid('cmd_', true),
            type: 'mcp_refresh',
            runId: $runId,
            payload: null === $serverName ? [] : ['serverName' => $serverName],
        );

        $this->writeCommandWithRetry($cmd);
    }

    public function shellExecute(string $command, string $sessionId, string $cwd): RunHandle
    {
        $this->assertSessionNotFailed();
        $this->activeRunId = $sessionId;
        $this->sessionId = $sessionId;
        $this->primaryRunId = $sessionId;
        if ($sessionId !== $this->extensionEvents->sessionId()) {
            // A first shell command selects a new session without a bootstrap.
            $this->extensionEventsLive = $this->selectForExtensions($sessionId, false);
        }
        $this->ensureProcessRunning();
        $this->waitForRuntimeReady();

        $cmd = new RuntimeCommand(
            id: uniqid('cmd_', true),
            type: UserCommandTypeEnum::ShellCommand->value,
            runId: $sessionId,
            payload: [
                'text' => $command,
                'cwd' => $cwd,
            ],
        );

        $this->writeCommandWithRetry($cmd);

        return new RunHandle(runId: $sessionId, status: 'running');
    }

    private function ensureProcessRunning(): void
    {
        if (null !== $this->fatalProtocolError) {
            return;
        }
        // Force a restart when the session has changed so the controller
        // and its consumer subprocesses are launched with the new session's
        // env vars (queue DSNs, HATFIELD_SESSION_ID).
        //
        // The `null !== $processSessionId` guard avoids a harmless but
        // wasteful stopProcess() / SIGTERM wait on the very first start()
        // call, when processSessionId is still null.
        //
        // Session-change and crash restarts use the same controller stop
        // grace (CONTROLLER_STOP_GRACE_SECONDS). It must exceed ConsumerSupervisor's
        // shared consumer+broker deadline so parent teardown cannot SIGKILL the
        // controller mid-shutdown (observed orphan: last of N consumers).
        $sessionChanged = null !== $this->sessionId
            && null !== $this->processSessionId
            && $this->sessionId !== $this->processSessionId;

        if ($sessionChanged) {
            $this->stopProcess();
        }

        if (null !== $this->process && $this->isProcessRunning() && !$this->recoveryPending) {
            return;
        }

        // An exited controller may have left the fatal diagnostic unread. Drain
        // all remaining bytes, including a partial line from an earlier poll,
        // before closing its pipes or allowing canonical crash recovery.
        $this->readEventBatch(drain: true);
        if (null !== $this->fatalProtocolError) {
            return;
        }

        $hadRunningProcess = null !== $this->process || $this->recoveryPending;
        $resumeRunId = $this->primaryRunId ?? $this->activeRunId;
        $this->recoveryPending = $hadRunningProcess && null !== $resumeRunId;

        if ($hadRunningProcess && !$sessionChanged) {
            $this->enforceRestartRateLimit();
        }

        $this->stopProcess();
        // Canonical catch-up replaces buffered data from the dead pipe. In
        // particular, old bootstrap packets cannot precede the new identity.
        $this->compactEventBuffer->clear();
        $this->spawnProcess();

        // If we had an active run before the crash, resume it transparently.
        if ($hadRunningProcess && null !== $resumeRunId) {
            $this->activeRunId = $resumeRunId;
            $previousRequestId = null !== $this->pendingSessionRestoring
                ? $this->pendingSessionRestoring->payload['previous_command_id']
                : $this->bootstrapCommandId;
            // Keep the last delivered identity until readiness and the resume
            // write succeed. A captured failure must not erase its predecessor.
            $this->bootstrapDescriptor = null;
            $this->bootstrapEnded = false;
            $this->resetSuffix();
            $this->waitForRuntimeReady();
            $this->compactEventBuffer->clear();
            $resume = new RuntimeCommand(
                id: uniqid('cmd_', true),
                type: 'resume',
                runId: $this->activeRunId,
                payload: [] !== $this->clientMcpServers ? ['mcp_servers' => $this->clientMcpServers] : [],
            );
            $this->writeCommand($resume);
            $this->bootstrapCommandId = $resume->id;
            $this->autoResumed = true;
            // Only this local restart decision can replace the UI's immutable
            // handle. Publish it before any frames from the replacement pipe.
            $this->pendingSessionRestoring = new RuntimeEvent(
                RuntimeEventTypeEnum::SessionRestoring->value,
                $this->activeRunId,
                0,
                ['previous_command_id' => $previousRequestId, 'command_id' => $resume->id],
            );
            $this->recoveryPending = false;
        }
    }

    /**
     * Spawn the controller child process and set up pipe plumbing.
     */
    private function spawnProcess(): void
    {
        $consolePath = $this->runtimeConfig->executablePath();

        if (!is_file($consolePath)) {
            throw new \RuntimeException(\sprintf('Console not found at %s', $consolePath));
        }

        $runtimeCwd = $this->runtimeConfig->runtimeCwd();

        $descriptors = [
            0 => ['pipe', 'r'], // stdin: parent writes JSONL commands
            1 => ['pipe', 'w'], // stdout: parent reads JSONL events
            2 => ['pipe', 'w'], // stderr: diagnostics/log leakage
        ];

        $currentEnv = getenv();
        if (null === $this->sessionId || '' === $this->sessionId) {
            throw new \LogicException('Controller startup requires a session identity.');
        }
        $queuePaths = SessionSqliteQueuePaths::forSession(
            $this->sessionStore->resolveSessionsBasePath(),
            $this->sessionId,
        );
        $env = array_merge(\is_array($currentEnv) ? $currentEnv : $_ENV, [
            'APP_ENV' => $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? 'prod',
            'APP_DEBUG' => $_SERVER['APP_DEBUG'] ?? $_ENV['APP_DEBUG'] ?? '0',
            // Parent publishes broker paths + DSNs so controller/consumer boots
            // resolve sqlite-queue transports before the broker is started.
            ...SessionSqliteQueueEnv::processEnv($queuePaths),
            // Pass session ID so the controller can identify and reap its own
            // orphaned consumers when a previous session was SIGKILL'd.
            'HATFIELD_SESSION_ID' => $this->sessionId,
            // Signal an approval channel so SafeGuard (and future approval-
            // capable extensions) can prompt instead of auto-blocking. The
            // controller and its messenger consumers inherit this env var.
            'HATFIELD_APPROVAL_CHANNEL' => 'controller',
            // Dedicated tool-filter env so messenger:consume workers (fresh
            // containers) reapply the same allowlist/denylist after extension
            // registration. ConsumerSupervisor inherits controller $_ENV.
            ...$this->toolFilterConfig->processEnv(),
        ]);

        $pipes = [];
        $process = @proc_open(
            [
                ...$this->runtimeConfig->executableCommand(),
                'agent', '--controller', '--cwd='.$runtimeCwd,
                ...$this->promptTemplatesConfig->controllerArgs(),
                ...$this->toolFilterConfig->controllerArgs(),
            ],
            $descriptors,
            $pipes,
            $runtimeCwd,
            $env,
        );

        if (!\is_resource($process)) {
            throw new RuntimeTransportException('Failed to start controller process via proc_open().');
        }

        /* @var array<int, resource> $pipes */
        $this->process = $process;
        $this->pipes = $pipes;
        $this->stdoutBuffer = '';
        $this->stderrBuffer = '';
        $this->runtimeReadyReceived = false;
        $this->processSessionId = $this->sessionId;

        stream_set_blocking($this->pipes[0], true);
        stream_set_blocking($this->pipes[1], false);
        stream_set_blocking($this->pipes[2], false);
    }

    /**
     * Enforce restart rate limiting: max MAX_RESTARTS per RESTART_WINDOW seconds.
     *
     * @throws RuntimeTransportException when the restart limit is exceeded
     */
    private function enforceRestartRateLimit(): void
    {
        $now = hrtime(true) / 1_000_000_000;

        // Prune timestamps outside the sliding window.
        foreach ($this->restartTimestamps as $i => $ts) {
            if ($now - $ts > self::RESTART_WINDOW) {
                unset($this->restartTimestamps[$i]);
            }
        }

        if (\count($this->restartTimestamps) >= self::MAX_RESTARTS) {
            throw new RuntimeTransportException(\sprintf('Controller process has crashed too many times (%d restarts in %.0fs).', self::MAX_RESTARTS, self::RESTART_WINDOW));
        }

        $this->restartTimestamps[] = $now;
    }

    /**
     * Wait for the controller to emit runtime.ready before sending commands.
     *
     * The controller boots the kernel and launches consumers before entering
     * the event loop. This method blocks until runtime.ready is received, up to
     * 15 seconds, and includes controller stderr when startup fails.
     */
    private function waitForRuntimeReady(): void
    {
        $this->assertSessionNotFailed();
        if ($this->runtimeReadyReceived) {
            return;
        }

        $timeout = 15.0;
        $deadlineNanoseconds = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (hrtime(true) < $deadlineNanoseconds) {
            foreach ($this->readEventBatch() as $event) {
                if ('runtime.ready' === $event->type) {
                    $this->runtimeReadyReceived = true;

                    continue;
                }

                $this->bufferEvent($event, 'read_events');
            }

            $this->assertSessionNotFailed();
            if ($this->runtimeReadyReceived) {
                return;
            }

            $this->assertProcessStillRunning('waiting for runtime.ready');

            usleep(10_000);
        }

        throw new RuntimeTransportException('Controller did not emit runtime.ready within '.$timeout.'s'."\n".$this->diagnosticOutput());
    }

    private function waitForBackgroundStopResult(RuntimeCommand $command): bool
    {
        $deadlineNanoseconds = hrtime(true) + 15_000_000_000;
        while (hrtime(true) < $deadlineNanoseconds) {
            $result = null;
            foreach ($this->readEventBatch() as $event) {
                if (($event->payload['commandId'] ?? null) === $command->id
                    && (RuntimeEventTypeEnum::CommandRejected->value === $event->type
                        || (RuntimeEventTypeEnum::BackgroundProcessStopCompleted->value === $event->type && $event->runId === $command->runId))) {
                    $result = $event;
                } else {
                    $this->bufferEvent($event, 'read_events');
                }
            }
            // Drain the complete read batch so a response cannot discard peer events.
            $this->assertSessionNotFailed();
            if (null !== $result) {
                if (RuntimeEventTypeEnum::CommandRejected->value === $result->type) {
                    throw new RuntimeTransportException('Controller rejected the background stop request.');
                }
                if (false === ($result->payload['available'] ?? null)) {
                    throw new BackgroundProcessUnavailableException('Background process is no longer available in this session.');
                }
                if (true !== ($result->payload['available'] ?? null) || !\is_bool($result->payload['stopped'] ?? null)) {
                    throw new RuntimeTransportException('Invalid controller background stop result.');
                }

                return $result->payload['stopped'];
            }
            $this->assertProcessStillRunning('waiting for bg_process.stop.completed');
            usleep(10_000);
        }

        throw new RuntimeTransportException('Controller did not emit bg_process.stop.completed within 15s'."\n".$this->diagnosticOutput());
    }

    private function waitForRepairResult(string $commandId, string $runId): RepairResult
    {
        $timeout = 15.0;
        $deadlineNanoseconds = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (hrtime(true) < $deadlineNanoseconds) {
            $repairResultEvent = null;
            foreach ($this->readEventBatch() as $event) {
                if ((RuntimeEventTypeEnum::SessionRepairCompleted->value === $event->type
                    && $event->runId === $runId
                    && ($event->payload['commandId'] ?? null) === $commandId)
                    || (RuntimeEventTypeEnum::CommandRejected->value === $event->type
                    && ($event->payload['commandId'] ?? null) === $commandId)) {
                    $repairResultEvent = $event;

                    continue;
                }

                if (RuntimeEventTypeEnum::RuntimeReady->value === $event->type) {
                    $this->runtimeReadyReceived = true;

                    continue;
                }

                $this->bufferEvent($event, 'read_events');
            }

            // A read batch can contain events after the repair response. Buffer
            // the entire batch before returning so live updates are not lost.
            $this->assertSessionNotFailed();
            if (null !== $repairResultEvent) {
                if (RuntimeEventTypeEnum::CommandRejected->value === $repairResultEvent->type
                    || 'completed' !== ($repairResultEvent->payload['status'] ?? null)) {
                    $cause = $repairResultEvent->payload['error'] ?? $repairResultEvent->payload['reason'] ?? null;
                    throw new RuntimeTransportException('Controller repair failed for run "'.$runId.'"'.(\is_string($cause) && '' !== $cause ? ': '.$cause : '.'));
                }

                return RepairResultNormalizer::fromArray($repairResultEvent->payload);
            }

            $this->assertProcessStillRunning('waiting for session.repair.completed');
            usleep(10_000);
        }

        throw new RuntimeTransportException('Controller did not emit session.repair.completed within '.$timeout.'s'."\n".$this->diagnosticOutput());
    }

    /**
     * @return iterable<RuntimeEvent>
     */
    private function drainBufferedEventsForRun(string $runId): iterable
    {
        foreach ($this->compactEventBuffer->drain($runId) as $event) {
            yield $event;
        }

        $this->syncWatermarkStateAfterBufferMutation();
    }

    private function bufferEvent(RuntimeEvent $event, string $reason): void
    {
        if ($event->isFatalProtocolError()) {
            return;
        }
        $observed = isset($this->observedChildRunIds[$event->runId])
            || ('' !== $event->runId && $event->runId === ($this->primaryRunId ?? ''));
        $this->compactEventBuffer->ingest($event, $observed);
        $this->maybeLogBufferCapacity($event->runId, $reason);
        $this->maybeLogBufferWatermark($reason);
    }

    private function maybeLogBufferCapacity(string $runId, string $reason): void
    {
        $size = $this->compactEventBuffer->totalTailCount();
        if ($size < self::EVENT_BUFFER_CAPACITY_LOG_THRESHOLD) {
            $this->eventBufferCapacityActive = false;
            $this->eventBufferCapacityLastLoggedAt = null;

            return;
        }

        $now = hrtime(true) / 1_000_000_000;
        $shouldLog = !$this->eventBufferCapacityActive
            || null === $this->eventBufferCapacityLastLoggedAt
            || ($now - $this->eventBufferCapacityLastLoggedAt) >= self::EVENT_BUFFER_WATERMARK_LOG_INTERVAL_SECONDS;

        if (!$shouldLog) {
            return;
        }

        $this->eventBufferCapacityActive = true;
        $this->eventBufferCapacityLastLoggedAt = $now;
        $this->logger->warning('JSONL compact event tail at max capacity', [
            'component' => 'JsonlProcessAgentSessionClient',
            'event_type' => 'jsonl_event_buffer.tail_at_capacity',
            'session_id' => $this->sessionId ?? '',
            'run_id' => $runId,
            'buffer_size' => $size,
            'threshold' => self::EVENT_BUFFER_CAPACITY_LOG_THRESHOLD,
            'reason' => $reason,
        ]);
    }

    private function maybeLogBufferWatermark(string $reason): void
    {
        $size = $this->compactEventBuffer->totalTailCount();
        if ($size < self::EVENT_BUFFER_WARNING_THRESHOLD) {
            $this->eventBufferWatermarkActive = false;
            $this->eventBufferWatermarkLastLoggedAt = null;

            return;
        }

        $now = hrtime(true) / 1_000_000_000;
        $shouldLog = !$this->eventBufferWatermarkActive
            || null === $this->eventBufferWatermarkLastLoggedAt
            || ($now - $this->eventBufferWatermarkLastLoggedAt) >= self::EVENT_BUFFER_WATERMARK_LOG_INTERVAL_SECONDS;

        if (!$shouldLog) {
            return;
        }

        $this->eventBufferWatermarkActive = true;
        $this->eventBufferWatermarkLastLoggedAt = $now;
        $this->logger->warning('JSONL event buffer crossed warning threshold', [
            'component' => 'JsonlProcessAgentSessionClient',
            'event_type' => 'jsonl_event_buffer.watermark',
            'session_id' => $this->sessionId ?? '',
            'run_id' => $this->activeRunId ?? '',
            'buffer_size' => $size,
            'threshold' => self::EVENT_BUFFER_WARNING_THRESHOLD,
            'reason' => $reason,
        ]);
    }

    private function syncWatermarkStateAfterBufferMutation(): void
    {
        $size = $this->compactEventBuffer->totalTailCount();
        if ($size < self::EVENT_BUFFER_WARNING_THRESHOLD) {
            $this->eventBufferWatermarkActive = false;
            $this->eventBufferWatermarkLastLoggedAt = null;
        }

        if ($size < self::EVENT_BUFFER_CAPACITY_LOG_THRESHOLD) {
            $this->eventBufferCapacityActive = false;
            $this->eventBufferCapacityLastLoggedAt = null;
        }
    }

    private function writeCommand(RuntimeCommand $command): void
    {
        $this->assertSessionNotFailed();
        if (null === $this->process || !isset($this->pipes[0]) || !\is_resource($this->pipes[0])) {
            throw new RuntimeTransportException('Controller stdin pipe is not available. '.$this->diagnosticOutput());
        }

        $line = JsonlCodec::encodeCommand($command);
        if (!JsonlCodec::write($this->pipes[0], $line)) {
            throw new RuntimeTransportException(rtrim('Failed to write command to controller stdin: '.(error_get_last()['message'] ?? ''), ': ').'. '.$this->diagnosticOutput());
        }

        fflush($this->pipes[0]);
    }

    /**
     * Write a command to the controller, restarting and retrying once on
     * pipe failure with structured logging.
     */
    private function writeCommandWithRetry(RuntimeCommand $command): void
    {
        $this->assertSessionNotFailed();
        try {
            $this->writeCommand($command);
        } catch (\RuntimeException $e) {
            // Pipe may have broken — restart and retry once.
            $this->logger->warning('Controller pipe broken, restarting and retrying', [
                'component' => 'JsonlProcessAgentSessionClient',
                'session_id' => $this->sessionId ?? '',
                'command_type' => $command->type,
                'command_id' => $command->id,
                'exception' => $e,
            ]);
            $this->ensureProcessRunning();
            // Recovery already sent the surviving parent resume. Retrying the
            // failed attach would supersede it with an identity the client lost.
            if ('resume' === $command->type && $command->runId === $this->primaryRunId
                && $this->autoResumed && $this->bootstrapCommandId !== $command->id) {
                $this->autoResumed = false;

                return;
            }
            $this->writeCommand($command);
        }
    }

    /**
     * Materialize every event yielded by one {@see readEvents()} call.
     *
     * {@see readEvents()} performs a single non-blocking stdout read, moves complete
     * lines out of {@see $stdoutBuffer}, then lazily decodes each line. Callers that
     * return or break mid-foreach over {@see readEvents()} abandon the generator and
     * lose any not-yet-yielded lines from that read. Always drain via this helper when
     * processing a read may stop before the generator exhausts.
     *
     * @return list<RuntimeEvent>
     */
    private function readEventBatch(bool $drain = false): array
    {
        $events = [];
        foreach ($this->readEvents($drain) as $event) {
            $events[] = $event;
        }

        return $events;
    }

    /**
     * @return iterable<RuntimeEvent>
     */
    private function readEvents(bool $drain): iterable
    {
        if (null === $this->process) {
            return;
        }

        $this->drainStderr();

        if (!isset($this->pipes[1]) || !\is_resource($this->pipes[1])) {
            return;
        }

        $chunk = $drain ? stream_get_contents($this->pipes[1]) : fread($this->pipes[1], 65536);
        if (false === $chunk || '' === $chunk) {
            return;
        }

        $this->stdoutBuffer .= $chunk;
        $lastNewline = strrpos($this->stdoutBuffer, "\n");
        if (false === $lastNewline) {
            return;
        }

        $complete = substr($this->stdoutBuffer, 0, $lastNewline + 1);
        $this->stdoutBuffer = substr($this->stdoutBuffer, $lastNewline + 1);

        foreach (explode("\n", $complete) as $line) {
            $trimmed = trim($line);
            if ('' === $trimmed) {
                continue;
            }

            try {
                $event = JsonlCodec::decodeEvent($trimmed);
            } catch (\JsonException|\RuntimeException $exception) {
                $this->logger->warning('Controller stdout line could not be decoded', [
                    'component' => 'JsonlProcessAgentSessionClient',
                    'event_type' => 'jsonl_client.malformed_stdout',
                    'session_id' => $this->sessionId ?? '',
                    'run_id' => $this->primaryRunId,
                    'line_bytes' => \strlen($trimmed),
                    'error' => DiagnosticMessageSanitizer::sanitize($exception->getMessage()),
                ]);
                // Skip malformed stdout lines, but preserve them as diagnostics.
                $this->stderrBuffer = ProcessDiagnosticTailBuffer::append($this->stderrBuffer, "\n[malformed stdout] ".$trimmed);
                continue;
            }
            if (RuntimeEventTypeEnum::SessionRestoring->value === $event->type) {
                // Replacement identity is trusted local lifecycle, never wire input.
                continue;
            }
            if ($event->isFatalProtocolError() && null === $this->fatalProtocolError) {
                $this->fatalProtocolError = $event;
                $error = $event->payload['error'] ?? null;
                $this->extensionEvents->close('failure', \is_string($error) ? $error : null);
            }
            if (RuntimeEventTypeEnum::BootstrapAvailable->value === $event->type) {
                if (!$this->runtimeReadyReceived || null === $this->bootstrapCommandId || ($event->payload['command_id'] ?? null) !== $this->bootstrapCommandId) {
                    continue;
                }
                $descriptor = SessionBootstrapDescriptorDTO::fromArray($event->payload);
                if ($descriptor->runId !== $event->runId || $descriptor->runId !== $this->primaryRunId) {
                    throw new RuntimeTransportException('Bootstrap availability does not match the attached run.');
                }
                if (null !== $this->bootstrapDescriptor && $descriptor->viewEpoch <= $this->bootstrapDescriptor->viewEpoch) {
                    continue;
                }
                $this->bootstrapDescriptor = $descriptor;
                $this->bootstrapEnded = false;
                $this->extensionEventsLive = false;
                $this->resetSuffix();
                $this->suffixCursor = $descriptor->canonicalSeq;
            } elseif (\in_array($event->type, [RuntimeEventTypeEnum::BootstrapFrame->value, RuntimeEventTypeEnum::BootstrapEnd->value, RuntimeEventTypeEnum::SessionReady->value], true)) {
                if (null === $this->bootstrapDescriptor || $event->runId !== $this->bootstrapDescriptor->runId
                    || ($event->payload['bootstrap_id'] ?? null) !== $this->bootstrapDescriptor->bootstrapId
                    || ($event->payload['view_epoch'] ?? null) !== $this->bootstrapDescriptor->viewEpoch) {
                    continue;
                }
                if (RuntimeEventTypeEnum::BootstrapEnd->value === $event->type) {
                    $end = SessionBootstrapDescriptorDTO::fromArray($event->payload);
                    if ($end->toArray() !== $this->bootstrapDescriptor->toArray()) {
                        throw new RuntimeTransportException('Bootstrap end does not match its sealed cut.');
                    }
                    $this->bootstrapEnded = true;
                } elseif (RuntimeEventTypeEnum::SessionReady->value === $event->type) {
                    if (!$this->bootstrapAcknowledged || 0 !== $this->suffixIndex || !\is_int($event->payload['canonical_seq'] ?? null)
                        || $event->payload['canonical_seq'] < $this->suffixCursor || !\is_int($event->payload['end_offset'] ?? null)
                        || $event->payload['end_offset'] < $this->bootstrapDescriptor->endOffset) {
                        throw new RuntimeTransportException('Session readiness does not match the delivered suffix.');
                    }
                    $this->suffixCursor = $event->payload['canonical_seq'];
                    $this->extensionEvents->resumeAfter($event->payload['canonical_seq']);
                    $this->extensionEventsLive = true;
                }
            } elseif (RuntimeEventTypeEnum::BootstrapSuffix->value === $event->type) {
                $event = $this->decodeSuffix($event);
                if (null === $event) {
                    continue;
                }
            }
            if ($this->extensionEventsLive) {
                $this->extensionEvents->publish($event);
            }
            yield $event;
        }
    }

    private function decodeSuffix(RuntimeEvent $frame): ?RuntimeEvent
    {
        $payload = $frame->payload;
        if (null === $this->bootstrapDescriptor || $frame->runId !== $this->bootstrapDescriptor->runId
            || ($payload['bootstrap_id'] ?? null) !== $this->bootstrapDescriptor->bootstrapId
            || ($payload['view_epoch'] ?? null) !== $this->bootstrapDescriptor->viewEpoch) {
            // An old transfer must neither append bytes nor reset a current record.
            return null;
        }
        if (!$this->bootstrapAcknowledged) {
            throw new RuntimeTransportException('Bootstrap suffix arrived before mount acknowledgement.');
        }
        $chunk = \is_string($payload['data'] ?? null) && \strlen($payload['data']) <= 43692 ? base64_decode($payload['data'], true) : false;
        if (false === $chunk || '' === $chunk || \strlen($chunk) > 32768 || !\is_int($payload['canonical_seq'] ?? null)
            || $payload['canonical_seq'] <= $this->suffixCursor
            || ($payload['index'] ?? null) !== $this->suffixIndex || !\is_bool($payload['last'] ?? null)
            || (0 !== $this->suffixIndex && $payload['canonical_seq'] !== $this->suffixSequence)) {
            throw new RuntimeTransportException('Invalid bounded bootstrap suffix frame.');
        }
        $this->suffixSequence = $payload['canonical_seq'];
        ++$this->suffixIndex;
        $this->suffixBuffer .= $chunk;
        if (\strlen($this->suffixBuffer) > 16 * 1024 * 1024) {
            throw new RuntimeTransportException('Bootstrap suffix record exceeds its byte budget.');
        }
        if (!$payload['last']) {
            return null;
        }
        $event = JsonlCodec::decodeEvent($this->suffixBuffer);
        if ($event->seq !== $this->suffixSequence || $event->runId !== $frame->runId) {
            throw new RuntimeTransportException('Bootstrap suffix record does not match its cursor.');
        }
        $this->suffixCursor = $event->seq;
        $this->suffixBuffer = '';
        $this->suffixSequence = $this->suffixIndex = 0;

        return $event;
    }

    /**
     * Selects the session for the extensions' session events, unless it is isolated: an isolated session (an ACP
     * systemPrompt in override mode) is never given to the publisher, so no listener sees its prompt, its answer
     * or any of its events, and none can deliver into it.
     */
    private function selectForExtensions(string $runId, bool $resumed): bool
    {
        if ($this->sessionStore->isIsolated($runId)) {
            return false;
        }
        $this->extensionEvents->select($runId, $resumed);

        return true;
    }

    private function resetSuffix(): void
    {
        $this->bootstrapAcknowledged = false;
        $this->suffixBuffer = '';
        $this->suffixSequence = $this->suffixIndex = $this->suffixCursor = 0;
    }

    private function assertProcessStillRunning(string $context): void
    {
        $this->assertSessionNotFailed();
        if (null === $this->process || $this->isProcessRunning()) {
            return;
        }

        // Exit can race the preceding non-blocking read in a readiness/start
        // wait. Preserve a final fatal frame before its cleanup closes stdout.
        $this->readEventBatch(drain: true);
        $this->assertSessionNotFailed();

        throw new RuntimeTransportException(\sprintf('Controller process exited while %s. %s', $context, $this->diagnosticOutput()));
    }

    private function assertSessionNotFailed(): void
    {
        if (null !== $this->fatalProtocolError) {
            throw new RuntimeTransportException((string) ($this->fatalProtocolError->payload['error'] ?? 'Controller reported a fatal session failure.'));
        }
    }

    /** @phpstan-impure */
    private function isProcessRunning(): bool
    {
        if (null === $this->process) {
            return false;
        }

        $status = proc_get_status($this->process);

        return true === $status['running'];
    }

    private function drainStderr(): void
    {
        if (!isset($this->pipes[2]) || !\is_resource($this->pipes[2])) {
            return;
        }

        $chunk = stream_get_contents($this->pipes[2]);
        if (false !== $chunk && '' !== $chunk) {
            $this->stderrBuffer = ProcessDiagnosticTailBuffer::append($this->stderrBuffer, $chunk);
        }
    }

    private function diagnosticOutput(): string
    {
        $this->drainStderr();

        $stderr = trim($this->stderrBuffer);
        $stdout = trim($this->stdoutBuffer);

        return \sprintf(
            'Controller diagnostics: stderr=%s stdout_buffer=%s',
            '' !== $stderr ? $stderr : '<empty>',
            '' !== $stdout ? $stdout : '<empty>',
        );
    }

    /**
     * Stop the controller subprocess under CONTROLLER_STOP_GRACE_SECONDS.
     *
     * One grace for all stop paths (session switch, crash recovery, close):
     * parent must outlive the controller's shared 5s consumer+broker shutdown
     * deadline (not sequential 5s+5s).
     */
    private function stopProcess(): void
    {
        foreach ($this->pipes as $pipe) {
            if (\is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        $this->pipes = [];

        if (null === $this->process) {
            return;
        }

        if ($this->isProcessRunning()) {
            @proc_terminate($this->process, \SIGTERM);
            $deadlineNanoseconds = hrtime(true) + (int) (self::CONTROLLER_STOP_GRACE_SECONDS * 1_000_000_000);
            while ($this->isProcessRunning() && hrtime(true) < $deadlineNanoseconds) {
                usleep(50_000);
            }
            if ($this->isProcessRunning()) {
                @proc_terminate($this->process, \SIGKILL);
            }
        }

        @proc_close($this->process);
        $this->process = null;
    }

    /**
     * Clear client-local state that must not cross a hard session boundary.
     *
     * Called from {@see shutdown()} after the owned controller/consumers stop.
     * Does not spawn a replacement process — /new drafts stay sessionless until
     * the first submit; /resume and start spawn after this reset.
     */
    private function resetSessionBoundaryState(): void
    {
        $this->fatalProtocolError = null;
        $this->recoveryPending = false;
        $this->pendingSessionRestoring = null;
        $this->bootstrapCommandId = null;
        $this->bootstrapDescriptor = null;
        $this->bootstrapEnded = false;
        $this->resetSuffix();
        $this->compactEventBuffer->clear();
        $this->observedChildRunIds = [];
        $this->stdoutBuffer = '';
        $this->stderrBuffer = '';
        $this->activeRunId = null;
        $this->primaryRunId = null;
        $this->sessionId = null;
        $this->processSessionId = null;
        $this->autoResumed = false;
        $this->runtimeReadyReceived = false;
        $this->eventBufferWatermarkActive = false;
        $this->eventBufferWatermarkLastLoggedAt = null;
        $this->eventBufferCapacityActive = false;
        $this->eventBufferCapacityLastLoggedAt = null;
        $this->extensionEventsLive = false;
        $this->extensionEvents->clear();
    }
}
