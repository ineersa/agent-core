<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool;

use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\CodingAgent\Application\BackgroundProcess\BashProcessActionEnum;
use Ineersa\CodingAgent\Application\BackgroundProcess\DTO\BashProcessSnapshotDTO;
use Ineersa\CodingAgent\Application\BackgroundProcess\DTO\RequestBashBackgroundDTO;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Entity\BackgroundProcessStatusEnum;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\BashProcessRecordDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\ForegroundBashProcessDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\NativeBashLaunchDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\NativeBashObservationDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\LogTailResult;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessLifecycle;
use Ineersa\CodingAgent\Tool\BackgroundProcess\ProcessStore;
use Ineersa\CodingAgent\Tool\BackgroundProcess\StartResult;
use Ineersa\CodingAgent\Tool\BackgroundProcess\StopResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Finder\Finder;

use function Amp\delay;

/**
 * Native process supervision with tool-local durable metadata.
 *
 * This is a facade that delegates database operations to ProcessStore
 * and OS/filesystem operations to ProcessLifecycle.
 *
 * Process lifecycle:
 *  1. start() launches the command in a new session/process group.
 *     Bash persists actual launch facts after native startup. A shell
 *     wrapper backgrounds the command as a distinct child process,
 *     redirects stdout/stderr to a log file, and records exit status
 *     to a status file on completion. The wrapper traps SIGTERM and
 *     forwards it to the child so TERM reaches the actual workload.
 *  2. The process runs independently — the PHP tool worker exits while
 *     the child continues in its own session.
 *  3. Subsequent accepted-background reads ask the metadata owner to observe
 *     liveness via /proc/<pid> on Linux or the status file.
 *  4. stop() sends SIGTERM to the process group (negative PGID), polls
 *     until exit or the configured grace deadline, then SIGKILL if still alive.
 *
 * Session ownership: user-facing list(), readLogTail(), and
 * stop() operations require an owning session and expose only rows explicitly
 * accepted as background work. Instance shutdown stops only native launches
 * still held by that instance; accepted launches have transferred out.
 *
 * Shutdown handling:
 * Call registerShutdownHandler() from production wiring (services.yaml)
 * to register a PHP shutdown function that calls shutdownCleanup() with
 * no session argument. That path reaps only unaccepted local native launches,
 * not accepted jobs or every unfinished row in the shared database.
 * This covers graceful exit (Ctrl+C, quit command,
 * normal script end) and fatal errors.
 *
 * In test environment (config/services_test.yaml), the shutdown handler
 * is intentionally omitted. IsolatedKernelTestCase removes the SQLite
 * database directory in tearDown() before PHP process shutdown, so a
 * registered shutdown function that queries Doctrine would crash with
 * "unable to open database file".
 *
 * Crash resilience: SIGKILL, OOM, or segfault bypass the shutdown
 * function, so controller startup removes accepted process state left by
 * the prior controller after it regains exclusive session ownership.
 *
 * If the installed runtime cannot create a process group, start() fails with a
 * clear exception rather than falling back to unsafe single-PID mode
 * that cannot reliably propagate signals to child workloads.
 *
 * Schema is managed by Doctrine migrations — no runtime DDL.
 * Migrations run once at AgentCommand startup before any manager call.
 *
 * @phpstan-type RetentionOutcomes array{
 *     removed_count: int, invalid_path_count: int, lock_unavailable_count: int,
 *     changed_or_ineligible_count: int, ambiguous_reference_count: int,
 *     sidecar_refused_count: int, sidecar_failed_count: int, row_retained_count: int
 * }
 */
final class BackgroundProcessManager
{
    private bool $shutdownRegistered = false;

    /** @var array<string, NativeBashLaunchDTO> statusPath => native launch */
    private array $nativeLaunches = [];

    /** @var array<int, int> Immutable record ID to monotonic TERM grace deadline. */
    private array $timeoutGraceDeadlines = [];

    public function __construct(
        private readonly ProcessStore $store,
        private readonly ProcessLifecycle $lifecycle,
        private readonly BackgroundProcessConfig $config,
        private readonly LoggerInterface $logger,
    ) {
        // Shutdown handler is NOT registered here. Call
        // registerShutdownHandler() from production wiring
        // (config/services.yaml) to enable automatic cleanup.
        // This avoids accumulating shutdown callbacks in tests
        // where many manager instances are constructed.
    }

    /**
     * Register a PHP shutdown function that terminates background
     * processes this PHP instance started when the process exits.
     *
     * On graceful shutdown (exit, Ctrl+C, fatal error), this calls
     * shutdownCleanup() with no session id, which TERM→grace→KILLs only
     * owned records from start() on this manager instance — never foreign
     * unfinished rows from the shared background-process database.
     * On hard crash (SIGKILL, OOM, segfault), the shutdown function
     * does not fire — BG processes survive for inspection or resume.
     *
     * Safe to call multiple times — idempotent.
     *
     * Tool workers also construct this manager. Accepted jobs release their
     * local handle and belong to the session, not the retiring worker.
     */
    public function registerShutdownHandler(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }

        $this->shutdownRegistered = true;

        register_shutdown_function(function (): void {
            $this->shutdownCleanup();
        });
    }

    // ─── Public lifecycle API ─────────────────────────────────────────

    /**
     * Launch and supervise a native process locally.
     *
     * The command is launched in a new session/process group
     * and wrapped in a shell harness that:
     *  - Records the wrapper PID to a .pid file
     *  - Redirects stdout/stderr to a .log file
     *  - Backgrounds the user command as a distinct child process so it
     *    inherits default SIGTERM handling (not SIG_IGN)
     *  - Traps SIGTERM and forwards it to the child process, then waits
     *    for the child and writes its exit code to a .status file
     *  - Also writes the child exit code after normal completion
     *
     * Forwarding TERM via a trap ensures $command receives a deliverable
     * signal with default disposition, while the wrapper survives long
     * enough to write the status sidecar.  When stop() sends SIGKILL
     * (after grace expires) the wrapper dies immediately and the status
     * file is not written; the owner observation marks that scenario as
     * "finished (unclean)".
     *
     * If the internal launcher is unavailable or fails, this
     * method throws rather than falling back to single-PID mode that
     * cannot safely propagate TERM to child workloads.
     *
     * @param string                $command     shell command to run in background.
     *                                           Must already be escaped if it contains
     *                                           user-controlled tokens.
     * @param string|null           $sessionId   optional session/run identifier for
     *                                           ownership scoping. When provided, the
     *                                           process is bound to this session.
     *                                           Pass null for unscoped operation.
     * @param array<string, string> $environment variables added to the command's environment
     *
     * @warning This method accepts raw shell commands and executes them via
     *          bash -c. Callers MUST escape all user-controlled tokens with
     *          escapeshellarg() before passing to start(). Do not pass
     *          unsanitized input or arguments as a flat string.
     *
     * @throws \RuntimeException on storage/launch failure
     */
    public function start(
        string $command,
        ?string $sessionId = null,
        ?string $toolCallId = null,
        ?int $deadlineNanoseconds = null,
        bool $backgroundRequested = false,
        ?string $invocationKey = null,
        ?int $foregroundDeadlineNanoseconds = null,
        array $environment = [],
    ): StartResult {
        $runId = $sessionId ?? '';
        $scoped = '' !== $runId && null !== $toolCallId && '' !== $toolCallId;
        $prefix = $this->nativePathPrefix($runId, $scoped ? hash('sha256', $invocationKey ?? $toolCallId) : bin2hex(random_bytes(32)));
        $pidFile = $prefix.'.pid';
        $statusFile = $prefix.'.status';
        $logFile = $prefix.'.log';

        $ownsInvocation = false;
        try {
            return $this->lifecycle->withSidecarLock($statusFile, function () use ($command, $environment, $runId, $toolCallId, $deadlineNanoseconds, $foregroundDeadlineNanoseconds, $backgroundRequested, $scoped, $pidFile, $statusFile, $logFile, &$ownsInvocation): StartResult {
                if (!$this->lifecycle->ownsSidecarPaths($logFile, $statusFile)) {
                    throw new \RuntimeException('Bash native paths are not owned sidecars.');
                }
                $id = $scoped ? $this->store->recordIdForStatusPath($statusFile, $runId) : null;
                $record = null === $id ? null : $this->store->snapshot($id);
                if (null !== $record && ($record->command !== $command || $record->toolCallId !== $toolCallId
                    || (ProcessLifecycle::canonicalSidecarPath($record->logPath) ?? $record->logPath) !== (ProcessLifecycle::canonicalSidecarPath($logFile) ?? $logFile))) {
                    throw new \RuntimeException('Bash intent conflicts with its existing native execution.');
                }
                $evidence = null !== $record || file_exists($pidFile) || file_exists($statusFile) || file_exists($logFile);
                $startedAt = $record?->startedAt;
                if ($evidence) {
                    $pid = $this->lifecycle->readPidFile($statusFile);
                    if (null === $pid || (null !== $record?->pid && $record->pid !== $pid)) {
                        throw new \RuntimeException('Bash execution has incomplete native identity; workload outcome is unknown.');
                    }
                    $pgid = $record?->pgid;
                    if (null === $this->lifecycle->readStatusFile($statusFile) && $this->lifecycle->isAlive($pid)) {
                        $pgid = $this->lifecycle->ownedPgid($pid, $statusFile);
                        if (null === $pgid || (null !== $record?->pgid && $record->pgid !== $pgid)) {
                            throw new \RuntimeException('Bash execution has no recoverable owned process group; workload outcome is unknown.');
                        }
                    }
                } else {
                    $launched = $this->lifecycle->launchProcess($command, $pidFile, $logFile, $statusFile, boundBashOutput: true, environment: $environment);
                    $pid = $launched['pid'];
                    $pgid = $launched['pgid'];
                }
                $accepted = null !== $record?->backgroundedAt;
                if (!$accepted) {
                    // Own the native launch before timestamp lookup or persistence can
                    // fail. Cleanup runs outside this lock and preserves replay evidence.
                    $this->nativeLaunches[$statusFile] = new NativeBashLaunchDTO(
                        pid: $pid, pgid: $pgid, sessionId: $runId, command: $command, toolCallId: $toolCallId,
                        deadlineNanoseconds: $record->deadlineNanoseconds ?? $deadlineNanoseconds,
                        backgroundRequested: $record->backgroundRequested ?? $backgroundRequested,
                        logPath: $logFile, statusPath: $statusFile, recordId: $id,
                    );
                    $ownsInvocation = true;
                }
                if (null === $startedAt) {
                    clearstatcache(true, $pidFile);
                    $timestamp = filemtime($pidFile);
                    if (false === $timestamp) {
                        throw new \RuntimeException('Bash execution has no recoverable native start time.');
                    }
                    $startedAt = new \DateTimeImmutable('@'.$timestamp);
                }
                $deadline = null !== $record ? $record->deadlineNanoseconds : $deadlineNanoseconds;
                if ($evidence) {
                    // Rebase fresh deadlines on the original launch when recovering a
                    // native invocation. An already persisted explicit deadline wins.
                    $elapsed = max(0.0, (float) Clock::get()->now()->format('U.u') - (float) $startedAt->format('U.u'));
                    $elapsedNs = (int) min($elapsed * 1_000_000_000, intdiv(\PHP_INT_MAX, 2));
                    if (null === $record && null !== $deadline) {
                        $deadline -= $elapsedNs;
                    }
                    if (null !== $foregroundDeadlineNanoseconds) {
                        $foregroundDeadlineNanoseconds -= $elapsedNs;
                    }
                }
                if ($scoped && null === $id) {
                    $id = $this->store->insertRecord([
                        'session_id' => $runId, 'tool_call_id' => $toolCallId, 'command' => $command,
                        'pid' => $pid, 'pgid' => $pgid, 'log_path' => $logFile, 'status_path' => $statusFile,
                        'started_at' => $startedAt, 'deadline_nanoseconds' => $deadline,
                        'background_requested' => $backgroundRequested,
                    ]);
                }
                $native = new NativeBashLaunchDTO(
                    pid: $pid, pgid: $pgid, sessionId: $runId, command: $command, toolCallId: $toolCallId,
                    deadlineNanoseconds: $deadline,
                    backgroundRequested: $record->backgroundRequested ?? $backgroundRequested,
                    logPath: $logFile, statusPath: $statusFile, recordId: $id,
                );
                if (!$accepted) {
                    $this->nativeLaunches[$statusFile] = $native;
                    $this->observeNative($native);
                }

                $foregroundDeadline = $foregroundDeadlineNanoseconds ?? $native->deadlineNanoseconds;
                if (null !== $foregroundDeadline && null !== $native->deadlineNanoseconds) {
                    $foregroundDeadline = min($foregroundDeadline, $native->deadlineNanoseconds);
                }

                return new StartResult($pid, $logFile, $statusFile, $foregroundDeadline, $accepted, $scoped);
            });
        } catch (\Throwable $error) {
            if ($ownsInvocation) {
                $this->releaseNativeInvocation($statusFile);
            }

            throw $error;
        }
    }

    /**
     * The state of the top-level Bash invocation started with $invocationKey in
     * $runId, read from its native sidecars. The wrapper claims its PID sidecar
     * before user code runs, while its row is inserted after native startup, so
     * a command it runs can ask before the row exists. Null when that
     * invocation never launched; running is false once its wrapper exited.
     *
     * @return array{running: bool, backgrounded: bool}|null
     */
    public function invocationState(string $runId, string $invocationKey): ?array
    {
        $statusPath = $this->nativePathPrefix($runId, hash('sha256', $invocationKey)).'.status';
        $pid = $this->lifecycle->readPidFile($statusPath);
        if (null === $pid) {
            return null;
        }
        $id = $this->store->recordIdForStatusPath($statusPath, $runId);

        return [
            'running' => null !== $this->lifecycle->ownedPgid($pid, $statusPath),
            'backgrounded' => null !== $id && null !== $this->store->snapshot($id)?->backgroundedAt,
        ];
    }

    /**
     * @return list<BashProcessRecordDTO>
     */
    public function list(string $sessionId): array
    {
        $records = [];
        foreach ($this->store->backgroundSnapshots($sessionId) as $candidate) {
            $record = $this->findByRecordId($candidate->id, $sessionId);
            if (null !== $record) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * Public PID lookup selects the newest retained row before filtering
     * ownership. Null covers both absence and a different session. Immutable record
     * IDs, not reusable PIDs, address foreground supervision.
     */
    public function find(int $pid, ?string $sessionId = null): ?BashProcessRecordDTO
    {
        $record = $this->store->latestSnapshot($pid);

        return null === $record ? null : $this->findByRecordId($record->id, $sessionId);
    }

    public function findByRecordId(int $id, ?string $sessionId = null): ?BashProcessRecordDTO
    {
        $record = $this->store->snapshot($id);
        if (null === $record || (null !== $sessionId && $record->sessionId !== $sessionId)) {
            return null;
        }
        if (null === $record->finishedAt) {
            $this->observeNativeAndPublish($record);
            $record = $this->store->snapshot($id) ?? $record;
        }

        return $record;
    }

    public function findByStatusPath(string $statusPath, ?string $sessionId = null): ?BashProcessRecordDTO
    {
        // Durable lookup only. Local supervisors use observeNativeByStatusPath().
        $resolvedSession = $sessionId ?? ($this->nativeLaunches[$statusPath]->sessionId ?? null);
        if (null === $resolvedSession) {
            return null;
        }
        $id = $this->store->recordIdForStatusPath($statusPath, $resolvedSession);
        if (null === $id) {
            return null;
        }

        return $this->findByRecordId($id, $resolvedSession);
    }

    /**
     * Observe the exact native launch identified by statusPath.
     *
     * Returns local supervision facts only. Never fabricates a durable row id.
     */
    public function observeNativeByStatusPath(string $statusPath, ?string $sessionId = null): ?NativeBashObservationDTO
    {
        $native = $this->nativeLaunches[$statusPath] ?? null;
        if (null === $native && null !== $sessionId) {
            $record = $this->findByStatusPath($statusPath, $sessionId);
            if (null !== $record?->pid && null !== $record->startedAt) {
                $native = new NativeBashLaunchDTO($record->pid, $record->pgid, $record->sessionId, $record->command, $record->toolCallId, $record->deadlineNanoseconds, $record->backgroundRequested, $record->logPath, $record->statusPath, $record->id);
            }
        }
        if (null === $native) {
            return null;
        }
        if (null !== $sessionId && $native->sessionId !== $sessionId) {
            return null;
        }

        return $this->observeNative($native);
    }

    public function readLogTail(string $sessionId, int $pid, ?int $maxChars = null): LogTailResult
    {
        $id = $this->store->acceptedRecordId($sessionId, $pid);
        if (null === $id) {
            throw new \RuntimeException(\sprintf('No background process found with PID %d for this session.', $pid));
        }

        return $this->readLogTailForRecord($id, $maxChars, $sessionId);
    }

    public function readLogTailForRecord(int $recordId, ?int $maxChars = null, ?string $sessionId = null): LogTailResult
    {
        $record = $this->findByRecordId($recordId, $sessionId);
        if (null === $record) {
            throw new \RuntimeException(\sprintf('No background process found with record ID %d for this session.', $recordId));
        }

        return $this->lifecycle->readLogTail($record->logPath, $maxChars ?? $this->config->logTailChars, null !== $record->finishedAt);
    }

    public function isAcceptedRecord(int $recordId, string $runId): bool
    {
        return $this->store->isAcceptedRecord($recordId, $runId);
    }

    /**
     * Stop a background process: TERM → grace → KILL.
     *
     * Targets the entire process group via negative PGID
     * (kill -TERM -<PGID>) only after validating the live wrapper and owned group.
     * Unverifiable native ownership refuses signalling; there is no PID fallback.
     *
     * @throws \RuntimeException when process not found or PID is invalid
     */
    public function stop(int $pid, string $sessionId): StopResult
    {
        // Defence-in-depth: reject non-positive PIDs that could cause
        // kill(0) or kill(-negative) to broadcast signals to the caller.
        if ($pid <= 0) {
            throw new \RuntimeException(\sprintf('Invalid PID %d for stop.', $pid));
        }

        $recordId = $this->store->acceptedRecordId($sessionId, $pid);

        if (null === $recordId) {
            throw new \RuntimeException(\sprintf('No background process found with PID %d for this session.', $pid));
        }

        return $this->stopProcessRecord($recordId, $sessionId);
    }

    /**
     * Request detachment of one exact foreground Bash invocation.
     *
     * This does not make a process notification-eligible. Its foreground worker
     * checks completion first and accepts the request only when returning the
     * original tool result as an acknowledgment. A finish/request race therefore
     * cannot produce both a foreground result and a completion notification.
     */
    public function requestBackground(string $runId, int $recordId, string $toolCallId): bool
    {
        if ('' === $runId || '' === $toolCallId) {
            return false;
        }

        $request = new RequestBashBackgroundDTO($runId, $recordId, $toolCallId);

        return $this->store->requestBackground($request, $this->lifecycle);
    }

    /**
     * Read-only selection snapshot. Native supervision and deadline enforcement
     * remain with the execution owner/poller, not TUI candidate discovery.
     *
     * @return list<ForegroundBashProcessDTO>
     */
    public function foregroundTools(string $runId): array
    {
        if ('' === $runId) {
            return [];
        }

        $candidates = [];
        foreach ($this->store->fetchForegroundTools($runId) as $process) {
            // Candidate discovery reads actual launch metadata without enforcing deadlines.
            $pid = $process->pid ?? $this->lifecycle->readPidFile($this->store->snapshot($process->id)?->statusPath);
            if (null !== $pid) {
                $candidates[] = new ForegroundBashProcessDTO($process->id, $pid, $process->toolCallId);
            }
        }

        return $candidates;
    }

    /**
     * Resolve a still-running background acceptance candidate.
     *
     * Callers must perform the freshest cancellation check after this returns
     * and before {@see acceptResolvedBackground()}, with no yield between them.
     *
     * @return array{kind: 'native', statusPath: string, pid: int, sessionId: string}|array{kind: 'record', statusPath: string, recordId: int, pid: ?int, sessionId: string}|null
     */
    public function resolveBackgroundAcceptance(string $statusPath, ?string $sessionId = null): ?array
    {
        $native = $this->nativeLaunches[$statusPath] ?? null;
        if (null !== $native) {
            $observed = $this->observeNative($native);
            if (null !== $sessionId && $observed->sessionId !== $sessionId) {
                throw new \RuntimeException('Bash background acceptance record/session mismatch.');
            }
            if (null !== $observed->finishedAt) {
                return null;
            }

            return [
                'kind' => 'native',
                'statusPath' => $statusPath,
                'pid' => $observed->pid,
                'sessionId' => $sessionId ?? $observed->sessionId,
            ];
        }

        $record = $this->findByStatusPath($statusPath, $sessionId);
        if (null === $record || (null !== $sessionId && $record->sessionId !== $sessionId)) {
            throw new \RuntimeException('Bash background acceptance record/session mismatch.');
        }
        if (null !== $record->finishedAt) {
            return null;
        }

        return [
            'kind' => 'record',
            'statusPath' => $statusPath,
            'recordId' => $record->id,
            'pid' => $record->pid,
            'sessionId' => $sessionId ?? $record->sessionId,
        ];
    }

    /**
     * Commit local acceptance for a candidate resolved by {@see resolveBackgroundAcceptance()}.
     *
     * @param array{kind: 'native', statusPath: string, pid: int, sessionId: string}|array{kind: 'record', statusPath: string, recordId: int, pid: ?int, sessionId: string} $candidate
     */
    public function acceptResolvedBackground(array $candidate, ?CancellationTokenInterface $cancellationToken = null, ?int $foregroundDeadlineNanoseconds = null): bool
    {
        $statusPath = $candidate['statusPath'];

        return $this->lifecycle->withSidecarLock($statusPath, function () use ($candidate, $statusPath, $cancellationToken, $foregroundDeadlineNanoseconds): bool {
            $id = $this->store->recordIdForStatusPath($statusPath, $candidate['sessionId']);
            $record = null === $id ? null : $this->store->snapshot($id);
            if (null !== $record?->backgroundedAt) {
                $this->releaseNativeLaunch($statusPath);

                return true;
            }
            // Lock acquisition can yield. Recheck cancellation after acquiring
            // it; an acceptance already committed by another delivery still wins.
            if ($cancellationToken?->isCancellationRequested() || (null !== $foregroundDeadlineNanoseconds && hrtime(true) >= $foregroundDeadlineNanoseconds)) {
                return false;
            }
            if (null !== $record?->finishedAt || null !== $this->lifecycle->readStatusFile($statusPath)
                || null === $record?->pid || !$this->lifecycle->isAlive($record->pid)) {
                return false;
            }
            if ('native' === $candidate['kind']) {
                $native = $this->nativeLaunches[$statusPath] ?? null;
                if (null === $native || $native->pid !== $candidate['pid'] || $native->sessionId !== $candidate['sessionId']) {
                    throw new \RuntimeException('Bash background acceptance native/session mismatch.');
                }
                $id = $this->store->recordIdForStatusPath($statusPath, $candidate['sessionId']);
                if (null === $id || !$this->store->acceptLocal($id, $candidate['sessionId'])) {
                    throw new \RuntimeException('Background acceptance requires the launched process record.');
                }
                $this->releaseNativeLaunch($statusPath);
                $this->logger->info('background_process.marked_backgrounded', [
                    'component' => 'tool.background_process',
                    'event_type' => 'background_process.marked_backgrounded',
                    'process_pid' => $candidate['pid'],
                    'status_path' => $statusPath,
                    'process_session_id' => $candidate['sessionId'],
                    'run_id' => $candidate['sessionId'],
                    'session_id' => $candidate['sessionId'],
                ]);

                return true;
            }

            if ($candidate['recordId'] > 0) {
                if (!$this->store->acceptLocal($candidate['recordId'], $candidate['sessionId'])) {
                    throw new \RuntimeException('Bash background acceptance record/session mismatch.');
                }
            }
            $this->releaseNativeLaunch($statusPath);
            $this->logger->info('background_process.marked_backgrounded', [
                'component' => 'tool.background_process',
                'event_type' => 'background_process.marked_backgrounded',
                'process_pid' => $candidate['pid'],
                'status_path' => $statusPath,
                'record_id' => $candidate['recordId'],
                'process_session_id' => $candidate['sessionId'],
                'run_id' => $candidate['sessionId'],
                'session_id' => $candidate['sessionId'],
            ]);

            return true;
        });
    }

    /**
     * Stop foreground work unless durable background acceptance already won.
     *
     * @return bool true when stopped; false when accepted ownership is preserved
     *
     * @throws \RuntimeException when record not found, session mismatch, or invalid state
     */
    public function stopForegroundByStatusPath(string $statusPath, ?string $sessionId = null): bool
    {
        return $this->lifecycle->withSidecarLock($statusPath, function () use ($statusPath, $sessionId): bool {
            $native = $this->nativeLaunches[$statusPath] ?? null;
            $record = null === $sessionId ? null : $this->findByStatusPath($statusPath, $sessionId);
            if (null !== $record?->backgroundedAt) {
                $this->releaseNativeLaunch($statusPath);

                return false;
            }
            if (null === $native || (null !== $sessionId && $native->sessionId !== $sessionId)) {
                throw new \RuntimeException('No locally owned foreground Bash invocation for this session.');
            }
            // Acceptance uses this same lock. Keep it through native ownership
            // lookup and signalling, including cooperative ps waits.
            $this->lifecycle->stopProcess($native->pid, $native->pgid, $statusPath);
            $this->observeNative($native);

            return true;
        });
    }

    /**
     * Read a log by the exact native paths retained from start().
     *
     * Used after local supervision releases the in-memory launch map.
     */
    public function readLogTailForNativePaths(string $logPath, string $statusPath, ?int $maxChars = null): LogTailResult
    {
        $finished = null !== $this->lifecycle->readStatusFile($statusPath);

        return $this->lifecycle->readLogTail($logPath, $maxChars ?? $this->config->logTailChars, $finished);
    }

    /**
     * Release the local native launch after the caller finished consuming output.
     *
     * Unaccepted launches delete their exact .pid/.status/.log set.
     * Accepted detached launches already released via {@see acceptResolvedBackground()}.
     */
    public function releaseNativeInvocation(string $statusPath): void
    {
        $native = $this->nativeLaunches[$statusPath] ?? null;
        if (null === $native) {
            return;
        }

        // Exceptional paths may still own a running unaccepted launch. Stop it
        // with existing native supervision before dropping the handle. Accepted
        // detach in another delivery is rechecked under the signalling lock.
        $exitCode = $this->lifecycle->readStatusFile($statusPath);
        if (null === $exitCode && $this->lifecycle->isAlive($native->pid)) {
            $this->stopForegroundByStatusPath($statusPath, '' !== $native->sessionId ? $native->sessionId : null);
            $native = $this->nativeLaunches[$statusPath] ?? null;
            if (null === $native) {
                return;
            }
        }

        $logPath = $native->logPath;
        $sessionId = $native->sessionId;
        $pid = $native->pid;
        $this->releaseNativeLaunch($statusPath);
        if ('' !== $sessionId && null !== $native->toolCallId && '' !== $native->toolCallId) {
            return;
        }
        $deleted = $this->lifecycle->withSidecarLock($statusPath, function () use ($logPath, $statusPath): bool {
            return $this->lifecycle->deleteLockedRecordSidecars($logPath, $statusPath);
        });
        if (!$deleted) {
            $this->logger->error('background_process.native_sidecar_cleanup_failed', [
                'component' => 'tool.background_process',
                'event_type' => 'background_process.native_sidecar_cleanup_failed',
                'status_path' => $statusPath,
                'log_path' => $logPath,
                'process_pid' => $pid,
                'process_session_id' => $sessionId,
                'run_id' => $sessionId,
                'session_id' => $sessionId,
            ]);
        }
    }

    /** @param int|null $deadlineNanoseconds hrtime(true) that ends the wait earlier than the stop grace */
    public function stopByRecordId(int $recordId, ?string $sessionId = null, bool $waitForExit = true, ?int $deadlineNanoseconds = null): StopResult
    {
        if ($recordId <= 0) {
            throw new \RuntimeException(\sprintf('Invalid record ID %d for stop.', $recordId));
        }

        $runId = $this->store->sessionForRecord($recordId);
        if (null === $runId || (null !== $sessionId && $runId !== $sessionId)) {
            throw new \RuntimeException(\sprintf('No background process found with record ID %d for this session.', $recordId));
        }

        return $this->stopProcessRecord($recordId, $runId, $waitForExit, $deadlineNanoseconds);
    }

    /**
     * Terminate background processes started by this manager instance.
     *
     * This PHP-shutdown fallback stops only unaccepted local foreground
     * launches still tracked in nativeLaunches. Accepted background jobs belong
     * to the session owner; the controller lifecycle listener owns session-wide
     * cleanup.
     *
     * @return int Number of processes terminated
     */
    public function shutdownCleanup(): int
    {
        return $this->reapUnacceptedNativeLaunches();
    }

    /**
     * Stop unreported wrappers after launchers stop; only deletion erases replay evidence.
     *
     * @param list<string> $runIds
     * @param int|null     $deadlineNanoseconds hrtime(true) that ends each wait earlier than the stop grace
     *
     * @return int Number of sidecars whose cleanup failed
     */
    public function cleanupSessionSidecars(array $runIds, bool $permanentDeletion = false, ?int $deadlineNanoseconds = null): int
    {
        if ([] === $runIds) {
            return 0;
        }
        $directory = $this->lifecycle->ensureStorageDir();
        $runsByPrefix = [];
        foreach ($runIds as $runId) {
            $runsByPrefix[hash('sha256', $runId)] = $runId;
        }
        $failed = 0;
        // The storage directory is shared by all sessions and retains completed
        // replay evidence. Scan it once, not once per owned child run: repeated
        // Finder traversals can exhaust the controller readiness deadline.
        foreach ((new Finder())->files()->in($directory)->depth('== 0')->name('/^[a-f0-9]{64}-[a-f0-9]{64}\.pid$/') as $file) {
            $runId = $runsByPrefix[substr($file->getFilename(), 0, 64)] ?? null;
            if (null === $runId) {
                continue;
            }
            $statusPath = substr($file->getPathname(), 0, -4).'.status';
            $logPath = substr($file->getPathname(), 0, -4).'.log';
            try {
                $this->lifecycle->withSidecarLock($statusPath, function () use ($runId, $statusPath, $logPath, $permanentDeletion, $deadlineNanoseconds): void {
                    if (null !== $this->store->recordIdForStatusPath($statusPath, $runId)) {
                        return; // A failed row cleanup must retain its native evidence.
                    }
                    if (!$this->lifecycle->ownsSidecarPaths($logPath, $statusPath)) {
                        throw new \RuntimeException('Session native cleanup encountered unsafe sidecars.');
                    }
                    $pid = $this->lifecycle->readPidFile($statusPath);
                    if (null === $pid) {
                        throw new \RuntimeException('Session native cleanup cannot establish wrapper ownership.');
                    }
                    $this->lifecycle->stopProcess($pid, $this->lifecycle->ownedPgid($pid, $statusPath), $statusPath, deadlineNanoseconds: $deadlineNanoseconds);
                    if ($permanentDeletion && !$this->lifecycle->deleteLockedRecordSidecars($logPath, $statusPath)) {
                        throw new \RuntimeException('Session native sidecar cleanup failed.');
                    }
                });
            } catch (\Throwable $exception) {
                // One unsafe wrapper must not prevent cleanup of other owned runs.
                ++$failed;
                $this->logger->warning('background_process.session_sidecar_cleanup_failed', [
                    'component' => 'tool.background_process',
                    'event_type' => 'background_process.session_sidecar_cleanup_failed',
                    'session_id' => $runId,
                    'run_id' => $runId,
                    'exception_class' => $exception::class,
                    'message' => DiagnosticMessageSanitizer::sanitize($exception->getMessage()),
                ]);
            }
        }

        return $failed;
    }

    /**
     * Permanent deletion removes finished metadata and its exact native sidecars
     * under the same lock used for launch, attachment and acceptance.
     */
    public function cleanupFinishedRecord(int $recordId, string $runId, ?\DateTimeImmutable $retentionCutoff = null): bool
    {
        $record = $this->store->snapshot($recordId);
        if (null === $record || $record->sessionId !== $runId) {
            return false;
        }
        if (null !== $retentionCutoff) {
            return 1 === $this->cleanupExpiredRecords([$record], $retentionCutoff)['removed_count'];
        }

        $statusPath = ProcessLifecycle::canonicalSidecarPath($record->statusPath);
        if (null === $statusPath) {
            return false;
        }

        return $this->lifecycle->withSidecarLock($statusPath, function () use ($recordId, $runId, $statusPath): bool {
            $record = $this->store->snapshot($recordId);
            if (null === $record || $record->sessionId !== $runId || null === $record->finishedAt
                || ProcessLifecycle::canonicalSidecarPath($record->statusPath) !== $statusPath) {
                return false;
            }
            $logPath = ProcessLifecycle::canonicalSidecarPath($record->logPath);
            if (null === $logPath || !$this->lifecycle->deleteLockedRecordSidecars($logPath, $statusPath)) {
                return false;
            }

            return null !== $this->processDecision($recordId, $runId, BashProcessActionEnum::DeleteFinished);
        });
    }

    /**
     * Each candidate lands in exactly one outcome, so the counts sum to the
     * number of records. Reasons existing checks cannot tell apart stay grouped.
     *
     * @param list<BashProcessRecordDTO> $records
     *
     * @return RetentionOutcomes
     */
    public function cleanupExpiredRecords(array $records, \DateTimeImmutable $cutoff): array
    {
        $outcomes = [
            'removed_count' => 0, 'invalid_path_count' => 0, 'lock_unavailable_count' => 0,
            'changed_or_ineligible_count' => 0, 'ambiguous_reference_count' => 0,
            'sidecar_refused_count' => 0, 'sidecar_failed_count' => 0, 'row_retained_count' => 0,
        ];
        foreach (array_chunk($records, ProcessLifecycle::LOCK_BATCH_SIZE) as $chunk) {
            $this->cleanupExpiredChunk($chunk, $cutoff, $outcomes);
        }

        return $outcomes;
    }

    /**
     * Native controller supervision uses scalar snapshots. ProcessLifecycle
     * validates current native evidence again before each signal.
     *
     * @param list<BashProcessRecordDTO>                            $records
     * @param \Closure(BashProcessRecordDTO, \Throwable): void|null $onError
     */
    public function refreshRecords(array $records, ?\Closure $onError = null): void
    {
        foreach (array_keys($this->timeoutGraceDeadlines) as $id) {
            $record = $this->store->snapshot($id);
            if (null === $record || null !== $record->finishedAt) {
                unset($this->timeoutGraceDeadlines[$id]);
            }
        }
        foreach ($records as $record) {
            try {
                $current = $this->processDecision($record->id, $record->sessionId, BashProcessActionEnum::Observe);
                if (null === $current || $current->finished) {
                    unset($this->timeoutGraceDeadlines[$record->id]);
                } else {
                    $snapshot = $this->store->snapshot($record->id);
                    if (null !== $snapshot && null !== $snapshot->backgroundedAt) {
                        if ($snapshot->stoppedByUser && !isset($this->timeoutGraceDeadlines[$record->id])) {
                            $this->stopProcessRecord($record->id, $record->sessionId, waitForExit: false);
                        } elseif (null !== $snapshot->deadlineNanoseconds && hrtime(true) >= $snapshot->deadlineNanoseconds) {
                            $this->superviseTimeout($snapshot);
                        }
                        if (isset($this->timeoutGraceDeadlines[$record->id]) && hrtime(true) >= $this->timeoutGraceDeadlines[$record->id]) {
                            $this->settleExpiredGrace($snapshot);
                        }
                    }
                }
            } catch (\Throwable $error) {
                if (null === $onError) {
                    throw $error;
                }
                $onError($record, $error);
            }
        }
    }

    /** Sidecar path without extension: stable for a scoped invocation, unique otherwise. */
    private function nativePathPrefix(string $runId, string $suffix): string
    {
        return $this->lifecycle->ensureStorageDir().'/'.('' !== $runId ? hash('sha256', $runId).'-'.$suffix : $suffix);
    }

    /**
     * @param list<BashProcessRecordDTO> $records
     * @param RetentionOutcomes          $outcomes
     */
    private function cleanupExpiredChunk(array $records, \DateTimeImmutable $cutoff, array &$outcomes): void
    {
        $candidates = [];
        $paths = [];
        foreach ($records as $record) {
            $statusPath = ProcessLifecycle::canonicalSidecarPath($record->statusPath);
            if (null === $statusPath) {
                ++$outcomes['invalid_path_count'];
            } else {
                $candidates[$record->id] = $record;
                $paths[$record->id] = $statusPath;
            }
        }
        $locks = $this->lifecycle->trySidecarLocks(array_values($paths));
        try {
            $ids = array_keys(array_filter($paths, static fn (string $path): bool => isset($locks[$path])));
            $outcomes['lock_unavailable_count'] += \count($paths) - \count($ids);
            if ([] === $ids) {
                return;
            }
            $current = $this->store->expiredSnapshotsForIds($ids, $cutoff);
            // Locked candidates the recheck no longer returns are absent or no longer eligible.
            $outcomes['changed_or_ineligible_count'] += \count($ids) - \count($current);
            $references = $this->store->sidecarReferences(array_keys($locks));
            $removed = [];
            foreach ($current as $record) {
                $candidate = $candidates[$record->id];
                $statusPath = $paths[$record->id];
                if ($record->sessionId !== $candidate->sessionId || $record->statusPath !== $candidate->statusPath
                    || $record->logPath !== $candidate->logPath) {
                    ++$outcomes['changed_or_ineligible_count'];
                    continue;
                }
                if (($references[$statusPath] ?? []) !== [$record->id]) {
                    ++$outcomes['ambiguous_reference_count'];
                    continue;
                }
                try {
                    if ($this->deleteExpiredSidecars($record, $statusPath)) {
                        $removed[] = $record->id;
                    } else {
                        ++$outcomes['sidecar_refused_count'];
                    }
                } catch (\Throwable $exception) {
                    ++$outcomes['sidecar_failed_count'];
                    // A local failure must not block unrelated finished records.
                    $this->logger->warning('background_process.retention_failed', [
                        'component' => 'tool.background_process', 'event_type' => 'background_process.retention_failed',
                        'run_id' => $record->sessionId, 'session_id' => $record->sessionId,
                        'record_id' => $record->id, 'exception' => $exception, 'message' => $exception->getMessage(),
                    ]);
                }
            }
            if ([] !== $removed) {
                $deleted = $this->store->deleteExpiredRecords($removed, $cutoff);
                $outcomes['removed_count'] += $deleted;
                // Sidecars are gone, but the row stopped being eligible before the guarded delete.
                $outcomes['row_retained_count'] += \count($removed) - $deleted;
            }
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }

    private function deleteExpiredSidecars(BashProcessRecordDTO $record, string $statusPath): bool
    {
        $logPath = ProcessLifecycle::canonicalSidecarPath($record->logPath);
        $prefix = '' === $record->sessionId ? '' : hash('sha256', $record->sessionId).'-';
        $directory = $this->config->storageDir;
        clearstatcache(true, $directory);
        // Only native Bash names, directly in this mount's canonical storage.
        // Never interpret arbitrary persisted paths as authority.
        if (null === $logPath || ProcessLifecycle::canonicalSidecarPath($record->statusPath) !== $statusPath
            || 1 !== preg_match('/^'.$prefix.'[a-f0-9]{64}\.log$/D', basename($logPath))
            || !is_dir($directory) || !is_readable($directory) || !is_executable($directory) || is_link($directory)
            || \dirname($logPath) !== realpath($directory)) {
            return false;
        }

        return $this->lifecycle->deleteLockedRecordSidecars($logPath, $statusPath);
    }

    private function superviseTimeout(BashProcessRecordDTO $record): void
    {
        if (isset($this->timeoutGraceDeadlines[$record->id])) {
            return;
        }
        $this->lifecycle->withSidecarLock($record->statusPath, function () use ($record): void {
            $decision = $this->processDecision($record->id, $record->sessionId, BashProcessActionEnum::Timeout);
            if (null === $decision || $decision->finished || !$decision->signalRequired) {
                return;
            }
            if (null === $decision->pid) {
                return;
            }
            $this->lifecycle->sendTerm($decision->pid, $decision->pgid, $decision->statusPath);
            $this->timeoutGraceDeadlines[$record->id] = hrtime(true) + $this->config->stopGraceSeconds * 1_000_000_000;
            $this->logger->info('background_process.timed_out', [
                'component' => 'tool.background_process',
                'event_type' => 'background_process.timed_out',
                'run_id' => $record->sessionId,
                'session_id' => $record->sessionId,
                'record_id' => $record->id,
            ]);
        });
    }

    private function settleExpiredGrace(BashProcessRecordDTO $record): void
    {
        $this->lifecycle->withSidecarLock($record->statusPath, function () use ($record): void {
            $decision = $this->processDecision($record->id, $record->sessionId, BashProcessActionEnum::Observe);
            if (null !== $decision && !$decision->finished && null !== $decision->pid) {
                $this->lifecycle->sendKill($decision->pid, $decision->pgid, $decision->statusPath);
                $this->lifecycle->writeStopMarker($decision->statusPath);
                $this->processDecision($record->id, $record->sessionId, BashProcessActionEnum::SettleTimeout);
            }
            unset($this->timeoutGraceDeadlines[$record->id]);
        });
    }

    /**
     * Native stop supervision retains only immutable snapshots across yields.
     */
    private function stopProcessRecord(int $recordId, string $runId, bool $waitForExit = true, ?int $deadlineNanoseconds = null): StopResult
    {
        $identity = $this->processDecision($recordId, $runId, BashProcessActionEnum::Observe);
        if (null === $identity) {
            throw new \RuntimeException('Background process is no longer available.');
        }

        // Maintenance must not delete completion evidence between the owner
        // decision and native signalling. Owner decisions do not take this lock.
        return $this->lifecycle->withSidecarLock($identity->statusPath, function () use ($recordId, $runId, $waitForExit, $deadlineNanoseconds): StopResult {
            $process = $this->processDecision($recordId, $runId, BashProcessActionEnum::Stop);
            if (null === $process) {
                throw new \RuntimeException('Background process is no longer available.');
            }
            if ($process->finished || !$process->signalRequired) {
                unset($this->timeoutGraceDeadlines[$recordId]);

                return new StopResult(pgid: $process->pgid, alreadyFinished: $process->finished, signalSent: 'none');
            }
            $pid = $process->pid;
            $pgid = $process->pgid;
            $statusPath = $process->statusPath;
            $graceSeconds = $this->config->stopGraceSeconds;
            $signalSent = 'none';
            if (null === $pid) {
                unset($this->timeoutGraceDeadlines[$recordId]);

                return new StopResult(pgid: $pgid, alreadyFinished: false, signalSent: 'none');
            }
            if (!isset($this->timeoutGraceDeadlines[$recordId])) {
                $this->lifecycle->sendTerm($pid, $pgid, $statusPath);
                $signalSent = 'term';
                $this->timeoutGraceDeadlines[$recordId] = hrtime(true) + $graceSeconds * 1_000_000_000;
            }
            if (!$waitForExit) {
                return new StopResult(pgid: $pgid, alreadyFinished: false, signalSent: $signalSent);
            }
            if ($graceSeconds > 0) {
                $deadlineNs = min($this->timeoutGraceDeadlines[$recordId], $deadlineNanoseconds ?? \PHP_INT_MAX);
                while (hrtime(true) < $deadlineNs) {
                    if (null !== $this->lifecycle->readStatusFile($statusPath) || !$this->lifecycle->isAlive($pid)) {
                        break;
                    }
                    delay(0.05);
                }
            }
            if (null === $this->lifecycle->readStatusFile($statusPath) && $this->lifecycle->isAlive($pid)) {
                $signalSent = 'term+kill';
                $this->lifecycle->sendKill($pid, $pgid, $statusPath);
            }
            $this->logger->info('background_process.stopped', [
                'component' => 'tool.background_process',
                'event_type' => 'background_process.stopped',
                'run_id' => $runId,
                'record_id' => $recordId,
                'process_pid' => $pid,
                'process_pgid' => $pgid,
                'signal_sent' => $signalSent,
                'grace_seconds' => $graceSeconds,
            ]);
            // Preserve the wrapper's real exit code; only an absent marker gets -1.
            if ('' !== $statusPath) {
                $this->lifecycle->writeStopMarker($statusPath);
            }
            $this->processDecision($recordId, $runId, BashProcessActionEnum::SettleStop);
            unset($this->timeoutGraceDeadlines[$recordId]);

            return new StopResult(pgid: $pgid, alreadyFinished: false, signalSent: $signalSent);
        });
    }

    private function observeNative(NativeBashLaunchDTO $native): NativeBashObservationDTO
    {
        $observation = $this->lifecycle->observeExit($native->statusPath, $native->pid);
        $exit = $observation->exit;
        $exitCode = $exit?->exitCode;
        $writerExitCode = $exit->logWriterExitCode ?? 0;
        $finished = $observation->exited;
        $stoppedByUser = false;
        $status = BackgroundProcessStatusEnum::Running;
        $finishedAt = null;
        $id = $native->recordId;
        $record = null === $id ? null : $this->store->snapshot($id);
        if (null !== $record && $record->sessionId !== $native->sessionId) {
            throw new \RuntimeException('Bash native execution does not belong to its session.');
        }
        $backgroundRequested = $native->backgroundRequested || ($record->backgroundRequested ?? false);
        $accepted = null !== $record?->backgroundedAt;
        if ($accepted) {
            $this->releaseNativeLaunch($native->statusPath);
        }
        if ($finished) {
            if (-1 === $exitCode) {
                $status = BackgroundProcessStatusEnum::Stopped;
                $stoppedByUser = true;
            } elseif (null !== $exitCode && 0 === $writerExitCode) {
                $status = BackgroundProcessStatusEnum::Finished;
            } else {
                $status = BackgroundProcessStatusEnum::FinishedUnclean;
            }
            $finishedAt = $record->finishedAt ?? Clock::get()->now();
            $this->publishFinished($native, $exitCode, $status, $stoppedByUser, $finishedAt);
        }

        return new NativeBashObservationDTO(
            pid: $native->pid,
            sessionId: $native->sessionId,
            command: $native->command,
            logPath: $native->logPath,
            statusPath: $native->statusPath,
            finishedAt: $finishedAt,
            exitCode: $exitCode,
            stoppedByUser: $stoppedByUser,
            toolCallId: $native->toolCallId,
            backgroundRequested: $backgroundRequested,
            status: $status,
            accepted: $accepted,
            logWriterExitCode: $writerExitCode,
        );
    }

    private function observeNativeAndPublish(BashProcessRecordDTO $record): void
    {
        if (isset($this->nativeLaunches[$record->statusPath])) {
            $this->observeNative($this->nativeLaunches[$record->statusPath]);

            return;
        }
        if (null === $record->pid || null === $record->startedAt) {
            return;
        }
        $observation = $this->lifecycle->observeExit($record->statusPath, $record->pid);
        if (!$observation->exited) {
            return;
        }
        $exit = $observation->exit;
        $exitCode = $exit?->exitCode;
        $status = -1 === $exitCode
            ? BackgroundProcessStatusEnum::Stopped
            : (null !== $exit && 0 === $exit->logWriterExitCode ? BackgroundProcessStatusEnum::Finished : BackgroundProcessStatusEnum::FinishedUnclean);
        // Timeout/stop intents mark Stopped before native exit evidence arrives.
        // Preserve that classification when the sidecar later reports completion,
        // matching ProcessStore::decide()'s settle path.
        if (BackgroundProcessStatusEnum::Stopped === $record->status) {
            $status = BackgroundProcessStatusEnum::Stopped;
        }
        $this->publishFinished(
            new NativeBashLaunchDTO(
                pid: $record->pid,
                pgid: $record->pgid,
                sessionId: $record->sessionId,
                command: $record->command,
                toolCallId: $record->toolCallId,
                deadlineNanoseconds: $record->deadlineNanoseconds,
                backgroundRequested: $record->backgroundRequested,
                logPath: $record->logPath,
                statusPath: $record->statusPath,
                recordId: $record->id,
            ),
            $exitCode,
            $status,
            $record->stoppedByUser || -1 === $exitCode,
            Clock::get()->now(),
        );
    }

    private function publishFinished(
        NativeBashLaunchDTO $native,
        ?int $exitCode,
        BackgroundProcessStatusEnum $status,
        bool $stoppedByUser,
        \DateTimeImmutable $finishedAt,
    ): void {
        $id = $native->recordId;
        if (null === $id || '' === $native->sessionId) {
            return;
        }
        $this->store->applyFinishedByRecord($id, $native->sessionId, $exitCode, $status, $stoppedByUser, $finishedAt);
    }

    private function releaseNativeLaunch(string $statusPath): void
    {
        unset($this->nativeLaunches[$statusPath]);
    }

    private function processDecision(int $recordId, string $runId, BashProcessActionEnum $action): ?BashProcessSnapshotDTO
    {
        return $this->store->decide($recordId, $runId, $action, $this->lifecycle);
    }

    /** Worker exit kills only unaccepted foreground launches it still owns. */
    private function reapUnacceptedNativeLaunches(): int
    {
        $count = 0;
        foreach ($this->nativeLaunches as $statusPath => $launch) {
            try {
                if (null !== $this->lifecycle->readStatusFile($launch->statusPath) || !$this->lifecycle->isAlive($launch->pid)) {
                    $this->releaseNativeLaunch($statusPath);
                    continue;
                }
                if ($this->stopForegroundByStatusPath($statusPath, '' !== $launch->sessionId ? $launch->sessionId : null)) {
                    ++$count;
                }
                $this->releaseNativeLaunch($statusPath);
            } catch (\Throwable $error) {
                $this->logger->error('background_process.native_reap_failed', [
                    'component' => 'tool.background_process',
                    'event_type' => 'background_process.native_reap_failed',
                    'session_id' => $launch->sessionId,
                    'run_id' => $launch->sessionId,
                    'status_path' => $statusPath,
                    'exception' => $error,
                ]);
            }
        }

        return $count;
    }

    // ─── Private helpers ─────────────────────────────────────────────
}
