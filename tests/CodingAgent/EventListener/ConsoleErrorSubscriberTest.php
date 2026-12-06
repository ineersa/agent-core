<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\EventListener;

use Ineersa\CodingAgent\EventListener\ConsoleErrorSubscriber;
use Ineersa\CodingAgent\Runtime\Contract\RuntimeErrorCaptureConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleSignalEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;
use Symfony\Component\Process\Process;

#[CoversClass(ConsoleErrorSubscriber::class)]
final class ConsoleErrorSubscriberTest extends TestCase
{
    private const string NON_PROTOCOL_OUTPUT = 'NON-PROTOCOL-OUTPUT-';
    private const string HANDLER_NEVER_RAN = 'SIGNAL-HANDLER-NEVER-RAN';

    public function testASignalExitInControllerModeKeepsOpenBuffersOffStdout(): void
    {
        $process = $this->runSignalExitFixture(true);

        $this->assertSame(143, $process->getExitCode(), self::describe($process));
        $this->assertStringNotContainsString(self::NON_PROTOCOL_OUTPUT, $process->getOutput(), self::describe($process));
        $this->assertStringNotContainsString(self::HANDLER_NEVER_RAN, $process->getOutput(), self::describe($process));
        $this->assertSame('', $process->getErrorOutput(), self::describe($process));
    }

    public function testTheSameSignalExitOutsideControllerModeFlushesTheOpenBuffer(): void
    {
        $process = $this->runSignalExitFixture(false);

        $this->assertSame(143, $process->getExitCode(), self::describe($process));
        // Both buffers: PHP flushes the inner one into the outer one, then the outer one.
        $this->assertStringContainsString(self::NON_PROTOCOL_OUTPUT.str_repeat('x', 100), $process->getOutput(), self::describe($process));
        $this->assertStringContainsString(self::NON_PROTOCOL_OUTPUT.str_repeat('y', 100), $process->getOutput(), self::describe($process));
        $this->assertStringNotContainsString(self::HANDLER_NEVER_RAN, $process->getOutput(), self::describe($process));
    }

    #[DataProvider('invocationsOutsideControllerMode')]
    public function testASignalLeavesOpenBuffersOutsideControllerMode(string $commandName, bool $controllerOption): void
    {
        $subscriber = new ConsoleErrorSubscriber(new RuntimeErrorCaptureConfig(), new NullLogger());
        $level = ob_get_level();
        ob_start();
        echo 'outer';
        ob_start();
        echo 'inner';

        try {
            $subscriber->onConsoleSignal(self::signalEvent($commandName, $controllerOption));

            $this->assertSame($level + 2, ob_get_level());
            $this->assertSame('inner', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    public static function invocationsOutsideControllerMode(): iterable
    {
        yield 'other command with the controller option' => ['extension_agent', true];
        yield 'agent without the controller option' => ['agent', false];
    }

    private function runSignalExitFixture(bool $controller): Process
    {
        if (!SignalRegistry::isSupported() || !\function_exists('posix_kill')) {
            $this->markTestSkipped('Needs pcntl signals and posix_kill().');
        }

        // The fixture exits by itself, through the signal handler or after its loop; the
        // timeout is only a safety cap.
        $process = new Process(
            [\PHP_BINARY, __DIR__.'/Support/SignalExitConsoleFixture.php', $controller ? 'controller' : 'plain'],
            env: ['HATFIELD_SESSION_ID' => false],
            timeout: 10,
        );
        $process->run();

        return $process;
    }

    private static function signalEvent(string $commandName, bool $controllerOption): ConsoleSignalEvent
    {
        $command = (new Command($commandName))->addOption('controller', null, InputOption::VALUE_NONE);

        return new ConsoleSignalEvent(
            $command,
            new ArrayInput($controllerOption ? ['--controller' => true] : []),
            new NullOutput(),
            \SIGTERM,
            143,
        );
    }

    private static function describe(Process $process): string
    {
        return 'exit code '.$process->getExitCode()
            ."\nstdout: ".substr($process->getOutput(), 0, 200)
            ."\nstderr: ".substr($process->getErrorOutput(), 0, 200);
    }
}
