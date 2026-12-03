<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Terminal;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\Tui\Terminal\CompleteWriteTerminal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramState;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramStatus;
use Symfony\Component\Tui\Terminal\VirtualTerminal;

final class CompleteWriteTerminalTest extends TestCase
{
    /**
     * A real pipe's backpressure and synchronous writable wait cannot be proved
     * with VirtualTerminal. The socket barriers select the interleaving; five
     * seconds is only a child-liveness safety cap, not a product delay.
     */
    public function testCompletesShortWritesBeforePublishingTheNextFrame(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertIsResource($server, $error);
        $control = null;
        $process = new Process([
            \PHP_BINARY,
            __DIR__.'/../Support/TerminalBackpressureProbe.php',
            ProjectDir::get().'/vendor/autoload.php',
            'tcp://'.stream_socket_get_name($server, false),
        ], timeout: 5);

        try {
            $process->start();
            $control = stream_socket_accept($server, 5);
            $this->assertIsResource($control, 'Writer must connect its owned control socket.');
            stream_set_timeout($control, 5);
            fwrite($control, "go\n");
            $this->assertSame("short\n", fgets($control));
            $this->assertSame("waiting\n", fgets($control), 'The reader remains held until writable readiness is requested.');

            // Only now drain stdout. A writer that silently returns after the
            // short write would send "complete" instead of requesting readiness.
            $process->wait();
            $this->assertSame("complete\n", fgets($control));
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $this->assertSame(str_repeat("frame row\r\n", 32768)."FINAL FRAME FOOTER\r\nNEXT FRAME\r\n", $process->getOutput());
        } finally {
            if (\is_resource($control)) {
                fclose($control);
            }
            fclose($server);
            // Draining also releases a child whose assertion failed before the
            // normal reader-release step; no owned writer is left behind.
            if ($process->isStarted()) {
                $process->wait();
            }
        }
    }

    public function testPeerCloseSurfacesTheOriginalWriteError(): void
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$output, $reader] = $pair;
        stream_set_blocking($output, false);
        fclose($reader);
        try {
            $terminal = new CompleteWriteTerminal(new VirtualTerminal(), $output);
            $this->expectException(\ErrorException::class);
            $this->expectExceptionMessage('Broken pipe');
            $terminal->write('not deliverable');
        } finally {
            fclose($output);
        }
    }

    public function testClosedOutputFailsInsteadOfWaiting(): void
    {
        $output = fopen('php://memory', 'w+b');
        $this->assertIsResource($output);
        $terminal = new CompleteWriteTerminal(new VirtualTerminal(), $output);
        fclose($output);
        $this->expectException(\TypeError::class);
        $terminal->write('closed');
    }

    public function testFlushFailureIsNotReportedAsSuccessfulOutput(): void
    {
        $wrapper = new class {
            public mixed $context;

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                return true;
            }

            public function stream_write(string $data): int
            {
                return \strlen($data);
            }

            public function stream_flush(): bool
            {
                return false;
            }
        };
        stream_wrapper_register('terminal-flush-failure', $wrapper::class);
        $output = fopen('terminal-flush-failure://output', 'wb');
        $this->assertIsResource($output);
        try {
            $terminal = new CompleteWriteTerminal(new VirtualTerminal(), $output);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Terminal output flush failed');
            $terminal->write('frame');
        } finally {
            fclose($output);
            stream_wrapper_unregister('terminal-flush-failure');
        }
    }

    public function testForwardsEveryOtherTerminalOperation(): void
    {
        $inner = new VirtualTerminal(columns: 101, rows: 53);
        $output = fopen('php://memory', 'w+b');
        $this->assertIsResource($output);
        $terminal = new CompleteWriteTerminal($inner, $output);
        try {
            $this->assertSame($inner->getEventDispatcher(), $terminal->getEventDispatcher());
            $this->assertSame(101, $terminal->getColumns());
            $this->assertSame(53, $terminal->getRows());
            $this->assertFalse($terminal->isKittyProtocolActive());
            $this->assertTrue($terminal->isVirtual());
            $input = '';
            $resized = false;
            $terminal->start(static function (string $data) use (&$input): void { $input .= $data; }, static function () use (&$resized): void { $resized = true; }, static function (): void {});
            $inner->simulateInput('x');
            $inner->simulateResize(102, 60);
            $this->assertSame('x', $input);
            $this->assertTrue($resized);
            $terminal->stop();

            foreach (['moveBy' => [2], 'hideCursor' => [], 'showCursor' => [], 'clearLine' => [], 'clearFromCursor' => [], 'clearScreen' => [], 'setTitle' => ['title'], 'bell' => [], 'clearProgramStatus' => ['task']] as $method => $arguments) {
                $inner->clearOutput();
                $terminal->$method(...$arguments);
                $actual = $inner->consumeOutput();
                $inner->$method(...$arguments);
                $this->assertSame($inner->consumeOutput(), $actual, $method);
            }
            $inner->clearOutput();
            $status = new ProgramStatus(ProgramState::Working);
            $terminal->setProgramStatus($status);
            $actual = $inner->consumeOutput();
            $inner->setProgramStatus($status);
            $this->assertSame($inner->consumeOutput(), $actual);
            $terminal->write('frame');
            rewind($output);
            $this->assertSame('frame', stream_get_contents($output));
        } finally {
            fclose($output);
        }
    }
}
