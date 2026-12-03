<?php

declare(strict_types=1);

namespace Ineersa\Tui\Tests\Terminal;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\Tui\Terminal\CompleteWriteTerminal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramState;
use Symfony\Component\Tui\Terminal\ProgramStatus\ProgramStatus;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Terminal\VirtualTerminal;

final class CompleteWriteTerminalTest extends TestCase
{
    /**
     * A real pipe's backpressure and synchronous writable wait cannot be proved
     * with VirtualTerminal. The socket barriers select the interleaving; five
     * seconds is only a child-liveness safety cap, not a product delay.
     */
    #[DataProvider('backpressureCases')]
    public function testCompletesShortWritesBeforePublishingTheNextFrame(bool $halfClosedSocket, bool $interrupt): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertIsResource($server, $error);
        $control = null;
        $reader = null;
        $outputServer = $halfClosedSocket ? stream_socket_server('tcp://127.0.0.1:0', $errno, $error) : null;
        if ($halfClosedSocket) {
            $this->assertIsResource($outputServer, $error);
        }
        $process = new Process([
            \PHP_BINARY,
            __DIR__.'/../Support/TerminalBackpressureProbe.php',
            ProjectDir::get().'/vendor/autoload.php',
            'tcp://'.stream_socket_get_name($server, false),
            $halfClosedSocket ? 'tcp://'.stream_socket_get_name($outputServer, false) : '',
            $interrupt ? 'interrupt' : '',
        ], timeout: 5);

        try {
            $process->start();
            $control = stream_socket_accept($server, 5);
            $this->assertIsResource($control, 'Writer must connect its owned control socket.');
            stream_set_timeout($control, 5);
            if ($halfClosedSocket) {
                $reader = stream_socket_accept($outputServer, 5);
                $this->assertIsResource($reader);
                stream_set_timeout($reader, 5);
                stream_socket_shutdown($reader, \STREAM_SHUT_WR);
            }
            fwrite($control, "go\n");
            $prefill = fgets($control);
            $this->assertMatchesRegularExpression('/^prefill [1-9][0-9]*\n$/', $prefill);
            $this->assertSame("short\n", fgets($control));
            $this->assertSame("waiting\n", fgets($control), 'The reader remains held until writable readiness is requested.');
            if ($interrupt) {
                $this->assertSame("injected\n", fgets($control));
            }

            // Only now drain stdout. A writer that silently returns after the
            // short write would send "complete" instead of requesting readiness.
            $received = $halfClosedSocket ? stream_get_contents($reader) : null;
            $process->wait();
            $completion = fgets($control);
            $this->assertMatchesRegularExpression('/^complete [1-9][0-9]*\n$/', $completion);
            $this->assertLessThanOrEqual(65536, (int) substr($completion, \strlen('complete ')), 'Retry slices must remain bounded.');
            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $expected = str_repeat('p', (int) substr($prefill, \strlen('prefill '))).str_repeat("frame row\r\n", 32768)."FINAL FRAME FOOTER\r\nNEXT FRAME\r\n";
            $this->assertSame($expected, $received ?? $process->getOutput());
        } finally {
            if (\is_resource($control)) {
                fclose($control);
            }
            fclose($server);
            if (\is_resource($reader)) {
                stream_get_contents($reader);
                fclose($reader);
            }
            if (\is_resource($outputServer)) {
                fclose($outputServer);
            }
            // Draining also releases a child whose assertion failed before the
            // normal reader-release step; no owned writer is left behind.
            if ($process->isStarted()) {
                $process->wait();
            }
        }
    }

    public static function backpressureCases(): iterable
    {
        yield 'native pipe' => [false, false];
        yield 'receive EOF does not close output' => [true, false];
        // Inject the documented warning at the stream boundary, not a timed
        // signal. Real SIGWINCH during blocked select is deliberately unclaimed.
        yield 'interrupted writable wait' => [false, true];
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

    #[DataProvider('cleanupFailureCases')]
    public function testFailureRestoresInnerTerminalAndKeepsTheOriginalException(bool $cleanupThrows): void
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$output, $reader] = $pair;
        fclose($reader);
        $logger = new TestLogger();
        $restored = false;
        $inner = $this->createMock(TerminalInterface::class);
        $inner->expects($this->once())->method('stop')->willReturnCallback(static function () use (&$restored, $cleanupThrows): void {
            trigger_error('fwrite(): secondary cleanup output failure', \E_USER_WARNING);
            $restored = true;
            if ($cleanupThrows) {
                throw new \RuntimeException('secondary cleanup exception');
            }
        });
        $terminal = new CompleteWriteTerminal($inner, $output, $logger, 'write-failure-session');
        try {
            $original = null;
            try {
                $terminal->write('sensitive frame content');
                $this->fail('A closed peer must fail.');
            } catch (\ErrorException $error) {
                $original = $error;
            }
            $this->assertTrue($restored);
            try {
                $terminal->write('later cleanup write');
                $this->fail('Later writes must preserve the first failure.');
            } catch (\ErrorException $error) {
                $this->assertSame($original, $error);
            }
            $this->assertSame($original, $logger->records[0]['context']['exception']);
            $this->assertSame('terminal.cleanup_output_warning', $logger->records[1]['context']['event_type']);
            $this->assertSame('write-failure-session', $logger->records[1]['context']['session_id']);
            if ($cleanupThrows) {
                $this->assertSame('terminal.cleanup_failed', $logger->records[2]['context']['event_type']);
                $this->assertSame('secondary cleanup exception', $logger->records[2]['context']['exception']->getMessage());
            }
            $this->assertStringNotContainsString('sensitive frame content', json_encode($logger->records, \JSON_THROW_ON_ERROR));
        } finally {
            fclose($output);
        }
    }

    public static function cleanupFailureCases(): iterable
    {
        yield 'secondary output warning' => [false];
        yield 'secondary cleanup exception' => [true];
    }

    public function testLoggerFailureDoesNotReplaceOriginalOrSkipRestoration(): void
    {
        $output = fopen('php://memory', 'w+b');
        $this->assertIsResource($output);
        fclose($output);
        $inner = $this->createMock(TerminalInterface::class);
        $inner->expects($this->once())->method('stop');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->willThrowException(new \RuntimeException('secondary logger failure'));
        $terminal = new CompleteWriteTerminal($inner, $output, $logger);
        $this->expectException(\TypeError::class);
        $terminal->write('closed output');
    }

    #[DataProvider('writeFailureCases')]
    public function testWriteAndFlushFailuresAreNotReportedAsSuccessfulOutput(bool $failWrite, string $operation): void
    {
        $wrapper = new class {
            public mixed $context;
            public static bool $failWrite = false;

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                return true;
            }

            public function stream_write(string $data): int|false
            {
                return self::$failWrite ? false : \strlen($data);
            }

            public function stream_flush(): bool
            {
                return self::$failWrite;
            }
        };
        $wrapper::$failWrite = $failWrite;
        stream_wrapper_register('terminal-flush-failure', $wrapper::class);
        $output = fopen('terminal-flush-failure://output', 'wb');
        $this->assertIsResource($output);
        try {
            $terminal = new CompleteWriteTerminal(new VirtualTerminal(), $output);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Terminal output '.$operation.' failed');
            $terminal->write('frame');
        } finally {
            fclose($output);
            stream_wrapper_unregister('terminal-flush-failure');
        }
    }

    public static function writeFailureCases(): iterable
    {
        yield 'write false without warning' => [true, 'write'];
        yield 'flush false without warning' => [false, 'flush'];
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
