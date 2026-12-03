<?php

declare(strict_types=1);

namespace Ineersa\Tui\Terminal;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\ErrorHandler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramStatus;
use Symfony\Component\Tui\Terminal\TerminalInterface;

/**
 * Workaround for symfony/tui Terminal::write silently accepting short writes.
 * Remove when upstream completes writes before returning to ScreenWriter.
 *
 * libuv can make stdin and stdout's shared tty description nonblocking. Waiting
 * synchronously preserves the frame writer's ordering: suspending its fiber
 * could let another render enter before the current frame state is committed.
 * Like blocking terminal output, this holds the UI while its reader is stalled.
 * Native lifecycle writes run with blocking output. Registering stdin during
 * start() can make the shared description nonblocking again; only subsequent
 * bytes routed through this decorator's write() receive complete-write handling.
 */
final class CompleteWriteTerminal implements TerminalInterface
{
    private const int WRITE_CHUNK_BYTES = 65536;

    private ?\Throwable $writeFailure = null;

    /** @param resource $output Borrowed stream; its owner retains the lifecycle. */
    public function __construct(
        private readonly TerminalInterface $inner,
        private readonly mixed $output,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?string $sessionId = null,
    ) {
    }

    public function write(string $data): void
    {
        if (null !== $this->writeFailure) {
            throw $this->writeFailure;
        }

        try {
            $this->writeAll($data);
        } catch (\Throwable $error) {
            $this->writeFailure = $error;
            $this->restoreAfterWriteFailure($error);
        }
    }

    public function start(callable $onInput, callable $onResize, callable $onKittyProtocolActivated): void
    {
        $this->prepareNativeOutput();
        $this->inner->start($onInput, $onResize, $onKittyProtocolActivated);
    }

    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->inner->getEventDispatcher();
    }

    public function stop(): void
    {
        $this->prepareNativeOutput();
        $this->inner->stop();
    }

    public function getColumns(): int
    {
        return $this->inner->getColumns();
    }

    public function getRows(): int
    {
        return $this->inner->getRows();
    }

    public function isKittyProtocolActive(): bool
    {
        return $this->inner->isKittyProtocolActive();
    }

    public function moveBy(int $lines): void
    {
        if ($lines > 0) {
            $this->write("\x1b[{$lines}B");
        } elseif ($lines < 0) {
            $this->write("\x1b[".(-$lines).'A');
        }
    }

    public function hideCursor(): void
    {
        $this->write("\x1b[?25l");
    }

    public function showCursor(): void
    {
        $this->write("\x1b[?25h");
    }

    public function clearLine(): void
    {
        $this->write("\x1b[2K");
    }

    public function clearFromCursor(): void
    {
        $this->write("\x1b[0J");
    }

    public function clearScreen(): void
    {
        $this->write("\x1b[2J\x1b[H");
    }

    public function setTitle(string $title): void
    {
        // Strip C0/C1 controls so a title cannot inject terminal escapes.
        $safe = preg_replace("/[\x00-\x1f\x7f]|\xc2[\x80-\x9f]/", '', $title);
        $this->write("\x1b]0;{$safe}\x07");
    }

    public function bell(): void
    {
        $this->write("\x07");
    }

    public function setProgramStatus(ProgramStatus $status): void
    {
        $this->write($status->toEscapeSequence());
    }

    public function clearProgramStatus(?string $id = null): void
    {
        $this->write(ProgramStatus::toClearEscapeSequence($id));
    }

    public function isVirtual(): bool
    {
        return $this->inner->isVirtual();
    }

    private function prepareNativeOutput(): void
    {
        if ($this->inner->isVirtual()) {
            return;
        }
        // Native lifecycle writes bypass this decorator. No event loop runs
        // inside stop(); leave the shared tty blocking after its watcher stops.
        try {
            if (false === ErrorHandler::call(stream_set_blocking(...), $this->output, true)) {
                throw new \RuntimeException('Could not make terminal lifecycle output blocking.');
            }
        } catch (\Throwable $error) {
            $this->logger->warning('tui.terminal_lifecycle.blocking_unavailable', [
                'component' => 'tui', 'event_type' => 'terminal.lifecycle_blocking_unavailable',
                'run_id' => $this->sessionId, 'session_id' => $this->sessionId, 'exception' => $error,
            ]);
        }
    }

    private function writeAll(string $data): void
    {
        $length = \strlen($data);
        $offset = 0;
        while ($offset < $length) {
            // Bound allocations when a large replay advances a few bytes at a time.
            $chunk = substr($data, $offset, self::WRITE_CHUNK_BYTES);
            // PHP reports ordinary nonblocking backpressure as zero bytes; a
            // real I/O warning must reach the caller unchanged, not be retried.
            /** @var int|false $written */
            $written = ErrorHandler::call(fwrite(...), $this->output, $chunk);
            if (false === $written) {
                throw new \RuntimeException('Terminal output write failed without an error message.');
            }
            $offset += $written;
            if ($written < \strlen($chunk)) {
                $this->waitUntilWritable();
            }
        }

        if (false === ErrorHandler::call(fflush(...), $this->output)) {
            throw new \RuntimeException('Terminal output flush failed without an error message.');
        }
    }

    private function restoreAfterWriteFailure(\Throwable $original): never
    {
        // Tui::stop writes before restoring the terminal. Restore here first:
        // later cleanup writes must rethrow the original failure, not strand
        // stdin in raw/no-echo mode. Native Terminal::stop also writes escape
        // sequences, so its secondary output warnings are intentional local
        // degradation; let watcher cancellation and stty restoration finish.
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            if (!str_starts_with($message, 'fwrite(') && !str_starts_with($message, 'fflush(')) {
                throw new \ErrorException($message, 0, $severity);
            }
            $warnings[] = $message;

            return true;
        });
        try {
            try {
                $this->inner->stop();
            } finally {
                restore_error_handler();
            }
        } catch (\Throwable $cleanupError) {
            // Log this intentional degradation after restoration, so a
            // logger failure cannot interrupt native terminal cleanup either.
            $this->reportWriteFailure($original, $warnings, $cleanupError);
        }
        $this->reportWriteFailure($original, $warnings);
    }

    /** @param list<string> $warnings */
    private function reportWriteFailure(\Throwable $original, array $warnings, ?\Throwable $cleanupFailure = null): never
    {
        try {
            $context = ['component' => 'tui', 'run_id' => $this->sessionId, 'session_id' => $this->sessionId];
            $this->logger->error('tui.terminal_write.failed', $context + ['event_type' => 'terminal.write_failed', 'exception' => $original]);
            foreach ($warnings as $message) {
                $this->logger->warning('tui.terminal_cleanup.output_warning', $context + ['event_type' => 'terminal.cleanup_output_warning', 'error_message' => $message]);
            }
            if (null !== $cleanupFailure) {
                $this->logger->warning('tui.terminal_cleanup.failed', $context + ['event_type' => 'terminal.cleanup_failed', 'exception' => $cleanupFailure]);
            }
        } finally {
            // Neither secondary cleanup nor logging failure may replace the
            // original output exception seen by the user and subsequent writes.
            throw $original;
        }
    }

    private function waitUntilWritable(): void
    {
        $interrupted = false;
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$interrupted): bool {
            // SIGWINCH may interrupt the wait. This is not an I/O failure: wait
            // again, without allowing an event-loop render to interleave.
            if (str_contains($message, '['.\PCNTL_EINTR.']:')) {
                $interrupted = true;

                return true;
            }

            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            do {
                $interrupted = false;
                $read = [];
                $write = [$this->output];
                $except = [];
                $ready = stream_select($read, $write, $except, null);
                /** @var bool $retry Updated by PHP's error handler during stream_select(). */
                $retry = $interrupted;
            } while ($retry);
            if (false === $ready) {
                throw new \RuntimeException('Terminal writable wait failed without an error message.');
            }
        } finally {
            restore_error_handler();
        }
    }
}
