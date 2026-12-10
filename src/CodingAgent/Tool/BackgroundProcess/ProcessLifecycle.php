<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tool\BackgroundProcess;

use Amp\Process\Process;
use Ineersa\AgentCore\Contract\Tool\Exception\MalformedToolResultException;
use Ineersa\CodingAgent\Config\BackgroundProcessConfig;
use Ineersa\CodingAgent\Runtime\Process\DetachedProcessLauncher;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\NativeExitObservationDTO;
use Ineersa\CodingAgent\Tool\BackgroundProcess\DTO\NativeProcessExitDTO;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Process\ExecutableFinder;

use function Amp\ByteStream\buffer;
use function Amp\delay;

/**
 * OS and filesystem operations for background process lifecycle.
 *
 * Handles process launch (detached session + shell wrapper), signal delivery
 * (TERM/KILL), liveness checks, PGID resolution, log file reading,
 * and cleanup of PID/status/log files on disk.
 *
 * Pure OS/filesystem layer — no database operations.
 */
final class ProcessLifecycle
{
    public const int LOCK_BATCH_SIZE = 64;

    private const int KILL_EXIT_WAIT_NANOSECONDS = 1_000_000_000;

    public function __construct(
        private readonly BackgroundProcessConfig $config,
        private readonly LoggerInterface $logger,
        private readonly LockFactory $lockFactory,
        private readonly RuntimeProcessConfig $runtime,
    ) {
    }

    // ─── Process launch ──────────────────────────────────────────────

    /**
     * Launch a command in a new session/process group via the installed runtime.
     *
     * Builds a shell wrapper that backgrounds the user command, traps
     * SIGTERM, and records exit status to a status file. Returns the
     * child PID and PGID.
     *
     * @param string                $command     The shell command to run. Must already be
     *                                           shell-escaped if it contains user tokens.
     * @param string                $pidFile     Path to the .pid file for wrapper PID record
     * @param string                $logFile     Path to the .log file for stdout/stderr
     * @param string                $statusFile  Path to the .status file for exit code
     * @param array<string, string> $environment Variables added over the user process environment
     *
     * @return array{pid: int, pgid: int|null}
     *
     * @throws \RuntimeException on launch failure
     */
    public function launchProcess(string $command, string $pidFile, string $logFile, string $statusFile, ?string $afterExit = null, bool $boundBashOutput = false, array $environment = []): array
    {
        // Use the same spelling in the native ownership marker and lock identity.
        // Unresolved launch directories retain their existing failure behavior.
        $pidFile = self::canonicalSidecarPath($pidFile) ?? $pidFile;
        $logFile = self::canonicalSidecarPath($logFile) ?? $logFile;
        $statusFile = self::canonicalSidecarPath($statusFile) ?? $statusFile;
        $bash = (new ExecutableFinder())->find('bash');
        if (null === $bash) {
            throw new \RuntimeException('Background processes require Bash on PATH.');
        }

        // Build a shell wrapper that:
        //  1. Exclusively claims pidFile before running the command
        //  2. Opens logFile before announcing readiness, then redirects output
        //  3. Backgrounds the user command as a child process (&) so
        //     the child inherits default SIGTERM (not ignored)
        //  4. Sets a SIGTERM trap in the wrapper that forwards TERM
        //     to the child, waits for it, writes the status, and exits
        //  5. Waits for the child on the normal path, stores child RC
        //     in a variable before echo so exit reflects child outcome
        // Bash uses a seekable log (not O_APPEND) and drains its pipe before
        // publishing status. Code mode keeps its existing direct redirection.
        $writer = implode(' ', array_map(escapeshellarg(...), [...$this->runtime->executableCommand(), BashLogWriter::FLAG]));
        // Bash 3.2 cannot wait for process substitution. Use an ordinary child
        // and hold both FIFO ends on FD 6 while opening the separate endpoints,
        // so a failed open cannot leave the other side blocked before readiness.
        $prepareOutput = $boundBashOutput
            ? 'writer_setup_failed() { rm -f '.escapeshellarg($pidFile).'; echo writer-setup-failed; exit 74; }; '
                .'WRITER_DIR=$(mktemp -d '.escapeshellarg(\dirname($statusFile).'/.bash-writer.XXXXXXXX').') || writer_setup_failed; '
                .'WRITER_FIFO="$WRITER_DIR/output"; '
                .'cleanup_writer_fifo() { rm -f "$WRITER_FIFO" && rmdir "$WRITER_DIR"; }; '
                .'mkfifo -m 600 "$WRITER_FIFO" && exec 6<>"$WRITER_FIFO" && exec 7<"$WRITER_FIFO" || { cleanup_writer_fifo; writer_setup_failed; }; '
                .$writer.' <&7 >&4 2>/dev/null 4>&- 6>&- 7<&- & WRITER_PID=$!; '
                .'exec 5>"$WRITER_FIFO" || { cleanup_writer_fifo; writer_setup_failed; }; exec 6>&- 7<&-; '
                .'cleanup_writer_fifo || writer_setup_failed; '
            : '';
        $redirect = $boundBashOutput ? 'exec </dev/null >/dev/null 2>&1 4>&-; ' : 'exec </dev/null >&4 2>&1 4>&-; ';
        $childOutput = $boundBashOutput ? ' >&5 2>&1 5>&-' : '';
        $finishOutput = $boundBashOutput
            ? 'wait "$WRITER_PID"; WRITER_RC=$?; echo "$RC $WRITER_RC" > "$STATUS_FILE"; '
            : 'echo "$RC" > "$STATUS_FILE"; ';
        $shellCode = \sprintf(
            'set -o noclobber; { echo $$ > %s; } 2>/dev/null || { echo claimed; exit 73; }; set +o noclobber; if ! { exec 4%s %s; }; then echo log-open-failed; exit 74; fi; %secho $$ || exit 74; %sbash -c %s%s & CHILD_PID=$!; %sSTATUS_FILE=%s; after_exit() { %s; }; trap \'kill -TERM $CHILD_PID 2>/dev/null; wait $CHILD_PID 2>/dev/null; echo $? > "$STATUS_FILE"; after_exit; exit\' TERM; wait $CHILD_PID 2>/dev/null; RC=$?; %safter_exit; exit $RC',
            escapeshellarg($pidFile),
            $boundBashOutput ? '>' : '>>',
            escapeshellarg($logFile),
            $prepareOutput,
            $redirect,
            escapeshellarg($command),
            $childOutput,
            $boundBashOutput ? 'exec 5>&-; ' : '',
            escapeshellarg($statusFile),
            $afterExit ?? ':',
            $finishOutput,
        );

        // The fork parent only reports whether it could fork. The detached
        // child owns the readiness pipe until exec (or an explicit failure),
        // and the Bash wrapper closes it by redirecting before running work.
        // Keep the workload in its own bash -c so its exit cannot bypass status.
        // The session's internal variables stay out of user commands; the
        // launcher, log writer and code-mode wakeup need none of them, and
        // code mode passes its own variables inline in the command.
        $launcher = Process::start([...$this->runtime->executableCommand(), DetachedProcessLauncher::FLAG, $bash, $shellCode], environment: [...RuntimeProcessConfig::userProcessEnvironment(), ...$environment]);
        $launcher->getStdin()->close();
        // Reading launch-pipe EOF cooperatively preserves wrapper readiness.
        $output = trim(buffer($launcher->getStdout()));
        $exitCode = $launcher->join();

        if (0 === $exitCode && 'claimed' === $output) {
            $pid = $this->readPidFile($statusFile);
            if (null === $pid) {
                throw new \RuntimeException('Bash wrapper claim exists without a valid PID; workload outcome is unknown.');
            }
            $pgid = $this->ownedPgid($pid, $statusFile);
            if (null === $this->readStatusFile($statusFile) && $this->isAlive($pid) && null === $pgid) {
                throw new \RuntimeException('Bash wrapper claim cannot be validated; workload outcome is unknown.');
            }

            return ['pid' => $pid, 'pgid' => $pgid];
        }
        if (0 !== $exitCode || !ctype_digit($output) || (int) $output <= 0) {
            throw new \RuntimeException(\sprintf('Failed to launch background process: launcher exit %d, readiness: %s (pid file: %s).', $exitCode, '' === $output ? 'missing' : $output, $pidFile));
        }

        $pid = (int) $output;
        $pgid = $this->resolvePgid($pid);

        return ['pid' => $pid, 'pgid' => $pgid];
    }

    // ─── Signal delivery ─────────────────────────────────────────────

    /**
     * Send SIGTERM to a process (or its process group).
     */
    public function sendTerm(int $pid, ?int $pgid, string $statusPath): void
    {
        $ownedGroup = $this->ownedPgid($pid, $statusPath);
        if (null === $ownedGroup || (null !== $pgid && $ownedGroup !== $pgid)) {
            if (null !== $this->readStatusFile($statusPath) || !$this->isAlive($pid)) {
                return;
            }
            throw new \RuntimeException('Refusing to signal a process without its owned native group.');
        }
        if (!posix_kill(-$ownedGroup, \SIGTERM)) {
            $this->logPosixFailure('signal_failed', $pid, ['process_pgid' => $ownedGroup, 'signal' => \SIGTERM]);
        }
    }

    /** Caller holds the exact sidecar lock through native validation and signal. */
    public function sendKill(int $pid, ?int $pgid, string $statusPath): void
    {
        $ownedGroup = $this->ownedPgid($pid, $statusPath);
        if (null === $ownedGroup || (null !== $pgid && $ownedGroup !== $pgid)) {
            if (null !== $this->readStatusFile($statusPath) || !$this->isAlive($pid)) {
                return;
            }
            throw new \RuntimeException('Refusing to signal a process without its owned native group.');
        }
        if (!posix_kill(-$ownedGroup, \SIGKILL)) {
            $this->logPosixFailure('signal_failed', $pid, ['process_pgid' => $ownedGroup, 'signal' => \SIGKILL]);

            return;
        }
        // KILL cannot be caught, but the wrapper exits only once scheduled.
        // Callers observe and settle the exit right after a stop, so wait for
        // it here; the bound covers a wrapper stuck in uninterruptible sleep.
        $deadline = hrtime(true) + self::KILL_EXIT_WAIT_NANOSECONDS;
        while ($this->isAlive($pid) && hrtime(true) < $deadline) {
            delay(0.01);
        }
    }

    /** Validate the live session wrapper, not merely a reusable PID or SQL row. */
    public function ownedPgid(int $pid, string $statusPath): ?int
    {
        $statusPath = self::canonicalSidecarPath($statusPath) ?? $statusPath;
        if (!$this->ownsSidecarPaths(substr($statusPath, 0, -7).'.log', $statusPath)
            || null !== $this->readStatusFile($statusPath) || $this->readPidFile($statusPath) !== $pid || !$this->isAlive($pid)) {
            return null;
        }
        $command = $this->commandLine($pid);
        if (null === $command || !str_contains($command, 'STATUS_FILE='.escapeshellarg($statusPath))) {
            return null;
        }
        $pgid = $this->resolvePgid($pid);

        return $pgid === $pid ? $pgid : null;
    }

    /** Caller holds the sidecar lock; every escalation revalidates native ownership. */
    public function stopProcess(int $pid, ?int $pgid, string $statusPath, bool $waitForExit = true): StopResult
    {
        if (null !== $this->readStatusFile($statusPath) || !$this->isAlive($pid)) {
            return new StopResult($pgid, true, 'none');
        }
        $this->sendTerm($pid, $pgid, $statusPath);
        if (!$waitForExit) {
            return new StopResult($pgid, false, 'TERM');
        }
        $deadline = hrtime(true) + $this->config->stopGraceSeconds * 1_000_000_000;
        while (null === $this->readStatusFile($statusPath) && $this->isAlive($pid) && hrtime(true) < $deadline) {
            delay(0.05);
        }
        $signal = 'TERM';
        if (null === $this->readStatusFile($statusPath) && $this->isAlive($pid)) {
            $this->sendKill($pid, $pgid, $statusPath);
            $signal = 'KILL';
        }
        $this->writeStopMarker($statusPath);

        return new StopResult($pgid, false, $signal);
    }
    // ─── Liveness / status ───────────────────────────────────────────

    /**
     * Check if a process is alive by examining /proc/<pid>.
     *
     * Clears PHP's path cache before reading /proc so a prior is_dir()
     * hit does not keep a dead PID "alive". Treats zombie (state Z)
     * entries as not alive — they still occupy /proc until reaped.
     *
     * Falls back to a POSIX signal-zero probe when /proc is unavailable.
     */
    public function isAlive(int $pid): bool
    {
        if ($pid <= 0 || $pid > 0x7FFFFFFF) {
            return false;
        }

        if (is_dir('/proc')) {
            $procDir = '/proc/'.$pid;
            clearstatcache(true, $procDir);

            if (!is_dir($procDir)) {
                return false;
            }

            $stat = @file_get_contents($procDir.'/stat');
            if (false === $stat) {
                return false;
            }

            // /proc/<pid>/stat: "pid (comm) state ..." — comm may contain
            // spaces/parentheses, so state is the first token after the
            // final ')' that closes the command name.
            $closeParen = strrpos($stat, ')');
            if (false === $closeParen) {
                return false;
            }

            $state = $stat[$closeParen + 2] ?? '';

            return 'Z' !== $state;
        }

        return posix_kill($pid, 0);
    }

    /**
     * Observe whether the wrapper has exited and with which status.
     *
     * The wrapper writes its status before it exits, so status read after the
     * PID is seen dead is complete. Reading status only before the liveness
     * check races that exit and reports a finished command without its code.
     * A synthetic stop marker (-1) records a signal attempt, not native exit.
     */
    public function observeExit(?string $statusPath, ?int $pid): NativeExitObservationDTO
    {
        $exit = $this->readNativeExit($statusPath);
        if (null !== $exit && -1 !== $exit->exitCode) {
            return new NativeExitObservationDTO($exit, true);
        }
        if (null === $pid || $this->isAlive($pid)) {
            return new NativeExitObservationDTO($exit, false);
        }

        return new NativeExitObservationDTO($this->readNativeExit($statusPath) ?? $exit, true);
    }

    /**
     * Read the exit code from a .status file written by the shell wrapper.
     *
     * @return int|null Exit code, or null if the status file doesn't exist or is unreadable
     */
    public function readStatusFile(?string $statusPath): ?int
    {
        return $this->readNativeExit($statusPath)?->exitCode;
    }

    /**
     * Passive recovery needs positive exit proof, never observeExit()'s PID fallback.
     * Bash's two-field normal marker follows writer drain; its one-field TERM
     * marker and synthetic -1 do not prove that the log writer has stopped.
     * Caller holds the exact sidecar lock through its metadata operation.
     *
     * @return array{exit: NativeProcessExitDTO, finishedAt: \DateTimeImmutable}|null
     */
    public function readRecoveryEvidence(string $logPath, string $statusPath, \DateTimeImmutable $cutoff): ?array
    {
        $marker = $this->readRecoveryMarker($logPath, $statusPath, $cutoff->getTimestamp());
        if (null === $marker || 1 !== preg_match('/^(0|[1-9][0-9]{0,2}) (0|[1-9][0-9]{0,2})\n$/D', $marker['raw'], $matches)
            || (int) $matches[1] > 255 || (int) $matches[2] > 255) {
            return null;
        }

        return [
            'exit' => new NativeProcessExitDTO((int) $matches[1], (int) $matches[2]),
            'finishedAt' => (new \DateTimeImmutable('@'.$marker['mtime']))->setTimezone($cutoff->getTimezone()),
        ];
    }

    /** Native status mtime, only when the wrapper proves its immediate PHP child exited. */
    public function readCodeModeExitMtime(string $logPath, string $statusPath): ?int
    {
        $marker = $this->readRecoveryMarker($logPath, $statusPath, null);
        // Code mode's wrapper waits for the immediate PHP process, not its
        // descendants. Signal-range codes can also mean an interrupted wait.
        if (null === $marker || 1 !== preg_match('/^(0|[1-9][0-9]{0,2})\n$/D', $marker['raw'], $matches) || (int) $matches[1] > 127) {
            return null;
        }

        return $marker['mtime'];
    }

    public function readNativeExit(?string $statusPath): ?NativeProcessExitDTO
    {
        if (!\is_string($statusPath) || '' === $statusPath || !is_file($statusPath)) {
            return null;
        }

        $exitCodeRaw = @file_get_contents($statusPath);
        if (false === $exitCodeRaw) {
            // file exists but read failed — log diagnostics
            $error = error_get_last();
            if (null !== $error) {
                $this->logger->debug('background_process.status_file_unreadable', [
                    'component' => 'tool.background_process',
                    'event_type' => 'background_process.status_file_unreadable',
                    'path' => $statusPath,
                    'error' => $error['message'],
                ]);
            }

            return null;
        }

        $trimmed = trim($exitCodeRaw);
        if (1 !== preg_match('/^(-?\d+)(?: (\d+))?$/D', $trimmed, $matches)) {
            return null;
        }

        return new NativeProcessExitDTO((int) $matches[1], (int) ($matches[2] ?? 0));
    }

    /**
     * Read the wrapper PID from the exact .pid sibling of a status path.
     *
     * Recovery reads the wrapper's exclusive claim before attaching to native
     * execution. Missing/invalid evidence means
     * not-yet-known, never a fabricated identity.
     */
    public function readPidFile(?string $statusPath): ?int
    {
        if (!\is_string($statusPath) || '' === $statusPath || !str_ends_with($statusPath, '.status')) {
            return null;
        }

        $pidPath = substr($statusPath, 0, -7).'.pid';
        if (!is_file($pidPath)) {
            return null;
        }

        clearstatcache(true, $pidPath);
        $raw = @file_get_contents($pidPath);
        if (false === $raw) {
            $error = error_get_last();
            if (null !== $error) {
                $this->logger->debug('background_process.pid_file_unreadable', [
                    'component' => 'tool.background_process',
                    'event_type' => 'background_process.pid_file_unreadable',
                    'path' => $pidPath,
                    'error' => $error['message'],
                ]);
            }

            return null;
        }

        $trimmed = trim($raw);
        if ('' === $trimmed || !ctype_digit($trimmed)) {
            return null;
        }

        $pid = (int) $trimmed;

        return $pid > 0 ? $pid : null;
    }

    /**
     * Write a user-stop marker to the status file.
     *
     * Only writes when the status file doesn't already exist (meaning
     * the wrapper hasn't written a real exit code yet). For the KILL
     * path no status file is written by the wrapper, so -1 provides
     * a record of the forced-stop attempt, not proof of native exit.
     */
    public function writeStopMarker(string $statusPath): void
    {
        if ('' === $statusPath || is_file($statusPath)) {
            return;
        }

        @file_put_contents($statusPath, (string) (-1));
    }

    // ─── PGID resolution ─────────────────────────────────────────────

    /**
     * Resolve the process group ID for a given PID.
     *
     * The detached launcher calls setsid() before exec; the wrapper only
     * publishes its PID after exec. No isolation retry is needed after readiness.
     */
    public function resolvePgid(int $pid): ?int
    {
        if ($pid <= 0 || $pid > 0x7FFFFFFF) {
            return null;
        }

        $pgid = posix_getpgid($pid);
        if (false === $pgid) {
            $this->logPosixFailure('pgid_lookup_failed', $pid);

            return null;
        }

        return $pgid > 0 ? $pgid : null;
    }

    // ─── Log file reading ────────────────────────────────────────────

    /**
     * Return the tail of a background process log file.
     *
     * Read one finite byte window from one open file. A growing log cannot
     * turn the whole-log path into an unbounded read after the size check.
     */
    public function readLogTail(string $logPath, int $maxChars, bool $final = true): LogTailResult
    {
        if ($maxChars < 1) {
            throw new \InvalidArgumentException('Process log read bound must be positive.');
        }
        if (!is_file($logPath) || !is_readable($logPath)) {
            return new LogTailResult(
                logPath: $logPath,
                content: '(log file not found or not readable)',
                truncated: false,
                totalBytes: 0,
            );
        }

        $file = new \SplFileObject($logPath, 'rb');
        $totalBytes = $file->fstat()['size'];
        $offset = max(0, $totalBytes - $maxChars);
        if (0 !== $file->fseek(max(0, $offset - 3))) {
            throw new \RuntimeException('Unable to seek process log.');
        }
        $prefix = $offset > 0 ? $file->fread(min(3, $offset)) : '';
        $content = $totalBytes > 0 ? $file->fread(min($maxChars, $totalBytes)) : '';
        if (false === $prefix || false === $content) {
            throw new \RuntimeException('Unable to read process log.');
        }
        if ($offset > 0) {
            // Up to three continuation bytes can belong to a character cut
            // by our left boundary. Verify against the preceding bytes before
            // dropping them, so invalid source bytes are never silently lost.
            $start = 0;
            while ($start < 3 && isset($content[$start]) && (\ord($content[$start]) & 0xC0) === 0x80) {
                ++$start;
            }
            for ($back = 1; $start > 0 && $back <= \strlen($prefix); ++$back) {
                $character = substr($prefix, -$back).substr($content, 0, $start);
                if (mb_check_encoding($character, 'UTF-8') && 1 === mb_strlen($character, 'UTF-8')) {
                    $content = substr($content, $start);
                    break;
                }
                if (!$final && $start === \strlen($content)
                    && $this->incompleteSuffixLength($character) === \strlen($character)) {
                    // Both read boundaries are inside the same live character.
                    $content = '';
                    break;
                }
            }
        }

        if (!$final) {
            // The live writer may be between bytes of one character. Withhold
            // only a legal incomplete suffix, including UTF-8's constrained
            // second-byte ranges. Subsequent reads see the suffix again.
            // mb_strcut cannot distinguish invalid source from incomplete input.
            $suffixLength = $this->incompleteSuffixLength($content);
            if ($suffixLength > 0) {
                $content = substr($content, 0, -$suffixLength);
            }
        }

        return new LogTailResult(
            logPath: $logPath,
            content: $this->displayLogText($content),
            truncated: $offset > 0,
            totalBytes: $totalBytes,
        );
    }

    // ─── Storage directory ───────────────────────────────────────────

    /**
     * Ensure the storage directory exists and return its resolved path.
     *
     * @throws \RuntimeException when directory cannot be created or is not writable
     */
    public function ensureStorageDir(): string
    {
        $bgDir = $this->config->storageDir;

        if (!is_dir($bgDir)) {
            $created = @mkdir($bgDir, 0750, recursive: true);
            if (!$created && !is_dir($bgDir)) {
                throw new \RuntimeException(\sprintf('Failed to create background process storage directory: %s', $bgDir));
            }
        }

        if (!is_writable($bgDir)) {
            throw new \RuntimeException(\sprintf('Background process storage directory is not writable: %s', $bgDir));
        }

        return $bgDir;
    }

    // ─── Cleanup ─────────────────────────────────────────────────────

    /**
     * Keep completion evidence stable from the owner decision through signalling.
     * Maintenance must not erase that evidence while a remote reply is in flight.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function withSidecarLock(string $statusPath, callable $operation): mixed
    {
        $lock = $this->lockFactory->createLock($this->sidecarLockKey($statusPath), autoRelease: false);
        while (!$lock->acquire()) {
            delay(0.02);
        }
        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    /**
     * Hold the available subset before reading its reference snapshot.
     * Never wait for a busy owner; missing/inaccessible directories remain unknown.
     *
     * @param list<string> $statusPaths
     *
     * @return array<string, LockInterface> Canonical status path => acquired lock
     */
    public function trySidecarLocks(array $statusPaths): array
    {
        $locks = [];
        try {
            foreach ($statusPaths as $path) {
                $canonical = self::canonicalSidecarPath($path);
                if (null === $canonical || isset($locks[$canonical])) {
                    continue;
                }
                $lock = $this->lockFactory->createLock($this->sidecarLockKey($canonical), autoRelease: false);
                if ($lock->acquire()) {
                    $locks[$canonical] = $lock;
                }
            }

            return $locks;
        } catch (\Throwable $exception) {
            foreach ($locks as $lock) {
                $lock->release();
            }
            throw $exception;
        }
    }

    /** Canonicalize the parent, not a status/log file that may not exist yet. */
    public static function canonicalSidecarPath(string $path): ?string
    {
        $directory = \dirname($path);
        clearstatcache(true, $directory);
        if (!is_dir($directory) || !is_readable($directory) || !is_executable($directory)
            || false === ($canonical = realpath($directory))) {
            return null;
        }

        return $canonical.'/'.basename($path);
    }

    /**
     * Delete only this record's exact .log/.status/.pid sibling set, after
     * verifying it belongs directly to the configured storage directory.
     * Caller must retain the exact sidecar lock through metadata retirement.
     *
     * @return bool false for invalid paths or a sidecar removal failure
     */
    public function deleteLockedRecordSidecars(string $logPath, string $statusPath, bool $keepStatus = false): bool
    {
        $paths = $this->validatedRemovalPaths($logPath, $statusPath);
        if (null === $paths) {
            return false;
        }
        // PID first: interrupted deletion leaves a row with incomplete identity,
        // so same-intent replay refuses instead of launching another command.
        [$pid, $status, $log] = $paths;
        foreach ($keepStatus ? [$pid, $log] : $paths as $path) {
            if (!$this->removeRegularSidecar($path)) {
                return false;
            }
        }

        return true;
    }

    /** Finish code-mode retirement after the other siblings and catalog row are gone. */
    public function deleteLockedCodeModeStatus(string $logPath, string $statusPath): bool
    {
        $paths = $this->validatedRemovalPaths($logPath, $statusPath);
        if (null === $paths) {
            return false;
        }
        [$pid, $status, $log] = $paths;

        return str_starts_with(basename($status), 'code-mode-') && !file_exists($pid) && !file_exists($log)
            && $this->removeRegularSidecar($status);
    }

    /** Validate the exact native sidecar set without deleting or signaling it. */
    public function ownsSidecarPaths(string $logPath, string $statusPath): bool
    {
        if (!str_ends_with($logPath, '.log')) {
            return false;
        }

        $directory = \dirname($logPath);
        $prefix = substr(basename($logPath), 0, -4);
        $expectedStatusPath = $directory.'/'.$prefix.'.status';
        $expectedPidPath = $directory.'/'.$prefix.'.pid';
        if ('' === $prefix || (self::canonicalSidecarPath($statusPath) ?? $statusPath) !== (self::canonicalSidecarPath($expectedStatusPath) ?? $expectedStatusPath)) {
            return false;
        }

        $configuredStorageDir = $this->config->storageDir;
        if (is_dir($configuredStorageDir)) {
            $canonicalStorageDir = realpath($configuredStorageDir);
            $canonicalRecordDirectory = realpath($directory);
            if (false === $canonicalStorageDir || false === $canonicalRecordDirectory || $canonicalRecordDirectory !== $canonicalStorageDir) {
                return false;
            }
        } elseif ($directory !== $configuredStorageDir) {
            return false;
        } else {
            foreach ([$logPath, $statusPath, $expectedPidPath] as $path) {
                if (is_file($path) || is_link($path)) {
                    return false;
                }
            }

            return true;
        }

        foreach ([$logPath, $statusPath, $expectedPidPath] as $path) {
            clearstatcache(true, $path);
            if (is_link($path)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The process's argv joined by spaces, as `ps -o command=` prints it.
     *
     * Reads /proc where it exists, as isAlive() does: container images such as
     * the slim Python ones ship without ps, and a failed lookup there refused
     * every stop of a live foreground command, so a timeout surfaced as an
     * ownership exception. ps remains the lookup on systems without /proc.
     */
    private function commandLine(int $pid): ?string
    {
        if (is_dir('/proc')) {
            $cmdline = @file_get_contents('/proc/'.$pid.'/cmdline');

            return false === $cmdline || '' === $cmdline ? null : rtrim(str_replace("\0", ' ', $cmdline));
        }
        try {
            $process = Process::start(['ps', '-ww', '-p', (string) $pid, '-o', 'command=']);
            $command = buffer($process->getStdout());
            $exitCode = $process->join();
        } catch (\Throwable $error) {
            $this->logger->warning('background_process.ownership_lookup_failed', [
                'component' => 'tool.background_process',
                'event_type' => 'background_process.ownership_lookup_failed',
                'process_pid' => $pid,
                'run_id' => null,
                'session_id' => null,
                'exception' => $error,
            ]);

            return null;
        }

        return 0 === $exitCode ? $command : null;
    }

    /** @return array{string, string, string}|null */
    private function validatedRemovalPaths(string $logPath, string $statusPath): ?array
    {
        $logPath = self::canonicalSidecarPath($logPath);
        $statusPath = self::canonicalSidecarPath($statusPath);
        if (null === $logPath || null === $statusPath || !$this->ownsSidecarPaths($logPath, $statusPath)) {
            return null;
        }
        $paths = [substr($statusPath, 0, -7).'.pid', $statusPath, $logPath];
        // Preflight the whole set before removing even the PID. The shared
        // ownership probe is also used by live owners and is not deletion policy.
        foreach ($paths as $path) {
            clearstatcache(true, $path);
            if (is_link($path) || (file_exists($path) && !is_file($path))) {
                return null;
            }
        }

        return $paths;
    }

    private function removeRegularSidecar(string $path): bool
    {
        clearstatcache(true, $path);

        return !is_link($path) && (is_file($path) ? @unlink($path) : !file_exists($path));
    }

    /** @return array{raw: string, mtime: int}|null */
    private function readRecoveryMarker(string $logPath, string $statusPath, ?int $bashCutoff): ?array
    {
        $directory = $this->config->storageDir;
        $codeMode = null === $bashCutoff;
        clearstatcache(true, $directory);
        if (!is_dir($directory) || !is_readable($directory) || !is_executable($directory) || is_link($directory)
            || \dirname($statusPath) !== realpath($directory)
            || ($codeMode && $directory !== realpath($directory))
            || 1 !== preg_match($codeMode ? '/^code-mode-[a-f0-9]{64}-[a-f0-9]{64}\.status$/D' : '/^[a-f0-9]{64}(?:-[a-f0-9]{64})?\.status$/D', basename($statusPath))
            || !$this->ownsSidecarPaths($logPath, $statusPath)) {
            return null;
        }
        $prefix = substr($statusPath, 0, -7);
        foreach ([$prefix.'.pid', $statusPath, $logPath] as $path) {
            clearstatcache(true, $path);
            if (is_link($path) || (file_exists($path) && (!is_file($path) || !is_readable($path)))) {
                return null;
            }
            if (null !== $bashCutoff && is_file($path) && (false === ($modified = filemtime($path)) || $modified >= $bashCutoff)) {
                return null;
            }
        }
        if (!is_file($statusPath) || false === ($size = filesize($statusPath)) || $size > 32) {
            return null;
        }
        $raw = @file_get_contents($statusPath, length: 33);
        if (false === $raw) {
            $this->logger->warning('background_process.recovery_marker_unreadable', [
                'component' => 'tool.background_process', 'event_type' => 'background_process.recovery_marker_unreadable',
                'run_id' => null, 'session_id' => null, 'error' => error_get_last()['message'] ?? 'Marker read failed.',
            ]);

            return null;
        }
        if (false === ($modified = filemtime($statusPath)) || (null !== $bashCutoff && $modified >= $bashCutoff)) {
            return null;
        }

        return ['raw' => $raw, 'mtime' => $modified];
    }

    private function sidecarLockKey(string $statusPath): string
    {
        // Canonical callers keep their old byte-identical key. Launch retains
        // its old fallback if its directory is unresolved; maintenance skips it.
        return 'bash.sidecars.'.hash('sha256', self::canonicalSidecarPath($statusPath) ?? $statusPath);
    }

    /** @param array<string, int> $context */
    private function logPosixFailure(string $event, int $pid, array $context = []): void
    {
        $errno = posix_get_last_error();
        $eventType = 'background_process.'.$event;
        $this->logger->warning($eventType, [
            'component' => 'tool.background_process',
            'event_type' => $eventType,
            'process_pid' => $pid,
            'errno' => $errno,
            'run_id' => null,
            'session_id' => null,
            ...$context,
        ]);
    }

    private function incompleteSuffixLength(string $content): int
    {
        $matched = preg_match(
            '/(?:[\xC2-\xDF]|\xE0[\xA0-\xBF]?|[\xE1-\xEC\xEE-\xEF][\x80-\xBF]?|\xED[\x80-\x9F]?|\xF0(?:[\x90-\xBF][\x80-\xBF]?)?|[\xF1-\xF3][\x80-\xBF]{0,2}|\xF4(?:[\x80-\x8F][\x80-\xBF]?)?)\z/',
            $content,
            $matches,
        );
        if (false === $matched) {
            throw new \LogicException('Invalid process log suffix pattern.');
        }

        return 1 === $matched ? \strlen($matches[0]) : 0;
    }

    private function displayLogText(string $content): string
    {
        if (mb_check_encoding($content, 'UTF-8')) {
            return $content;
        }

        // Do not turn an invalid result into a successful, altered text view.
        // The process artifact and its recorded exit status remain untouched.
        throw new MalformedToolResultException();
    }
}
