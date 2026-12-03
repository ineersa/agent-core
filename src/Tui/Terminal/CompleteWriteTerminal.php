<?php

declare(strict_types=1);

namespace Ineersa\Tui\Terminal;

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
final readonly class CompleteWriteTerminal implements TerminalInterface
{
    /** @param resource $output Borrowed stream; its owner retains the lifecycle. */
    public function __construct(private TerminalInterface $inner, private mixed $output)
    {
    }

    public function write(string $data): void
    {
        $length = \strlen($data);
        $offset = 0;
        while ($offset < $length) {
            // PHP reports ordinary nonblocking backpressure as zero bytes; a
            // real I/O warning must reach the caller unchanged, not be retried.
            /** @var int|false $written */
            $written = ErrorHandler::call(fwrite(...), $this->output, substr($data, $offset));
            if (false === $written) {
                throw new \RuntimeException('Terminal output write failed without an error message.');
            }
            $offset += $written;
            if ($offset === $length) {
                break;
            }
            if (feof($this->output)) {
                throw new \RuntimeException('Terminal output closed before the frame was written.');
            }

            $this->waitUntilWritable();
        }

        if (false === ErrorHandler::call(fflush(...), $this->output)) {
            throw new \RuntimeException('Terminal output flush failed without an error message.');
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
