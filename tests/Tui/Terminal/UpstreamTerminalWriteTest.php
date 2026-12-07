<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Terminal;

use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Behavior coverage of the library Terminal::write() that the TUI uses directly.
 */
final class UpstreamTerminalWriteTest extends TestCase
{
    /**
     * A real pipe's backpressure cannot be proved with VirtualTerminal, and the
     * library terminal writes to STDOUT itself. The child fills the pipe and
     * publishes its capacity before writing a frame larger than that capacity,
     * so the first fwrite is always short even if the parent is already
     * draining. Five seconds is only a child-liveness safety cap, not a product
     * delay.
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
            $prefillLine = fgets($control);
            $this->assertIsString($prefillLine);
            $this->assertMatchesRegularExpression('/^prefill [1-9][0-9]*\n$/', $prefillLine);
            $prefill = (int) substr($prefillLine, \strlen('prefill '));
            $row = "frame row\r\n";

            // Draining now releases a writer waiting for writable output. One that
            // silently returned after the short write has already exited instead.
            $process->wait();
            $this->assertSame("complete\n", fgets($control));
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $this->assertSame(
                str_repeat('p', $prefill).str_repeat($row, intdiv(2 * $prefill, \strlen($row)) + 1)."FINAL FRAME FOOTER\r\nNEXT FRAME\r\n",
                $process->getOutput(),
            );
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
}
