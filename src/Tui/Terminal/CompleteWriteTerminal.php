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
        $this->inner->start($onInput, $onResize, $onKittyProtocolActivated);
    }

    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->inner->getEventDispatcher();
    }

    public function stop(): void
    {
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
        $this->inner->moveBy($lines);
    }

    public function hideCursor(): void
    {
        $this->inner->hideCursor();
    }

    public function showCursor(): void
    {
        $this->inner->showCursor();
    }

    public function clearLine(): void
    {
        $this->inner->clearLine();
    }

    public function clearFromCursor(): void
    {
        $this->inner->clearFromCursor();
    }

    public function clearScreen(): void
    {
        $this->inner->clearScreen();
    }

    public function setTitle(string $title): void
    {
        $this->inner->setTitle($title);
    }

    public function bell(): void
    {
        $this->inner->bell();
    }

    public function setProgramStatus(ProgramStatus $status): void
    {
        $this->inner->setProgramStatus($status);
    }

    public function clearProgramStatus(?string $id = null): void
    {
        $this->inner->clearProgramStatus($id);
    }

    public function isVirtual(): bool
    {
        return $this->inner->isVirtual();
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
