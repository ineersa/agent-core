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
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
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
        $process = $this->runSignalExitFixture('controller');

        $this->assertSame(143, $process->getExitCode(), self::describe($process));
        $this->assertSame('', $process->getOutput(), self::describe($process));
        $this->assertSame('', $process->getErrorOutput(), self::describe($process));
    }

    public function testASignalExitStillEndsAndStaysOffStdoutBelowANonRemovableBuffer(): void
    {
        $process = $this->runSignalExitFixture('unremovable');

        $this->assertSame(143, $process->getExitCode(), self::describe($process));
        $this->assertSame('', $process->getOutput(), self::describe($process));
        $this->assertSame('', $process->getErrorOutput(), self::describe($process));
    }

    public function testTheSameSignalExitOutsideControllerModeFlushesTheOpenBuffers(): void
    {
        $process = $this->runSignalExitFixture('plain');

        $this->assertSame(143, $process->getExitCode(), self::describe($process));
        // Every buffer: PHP flushes the inner ones into the outer one, then the outer one.
        $this->assertStringContainsString(self::NON_PROTOCOL_OUTPUT.str_repeat('x', 100), $process->getOutput(), self::describe($process));
        $this->assertStringContainsString(self::NON_PROTOCOL_OUTPUT.str_repeat('y', 100), $process->getOutput(), self::describe($process));
        $this->assertStringNotContainsString(self::HANDLER_NEVER_RAN, $process->getErrorOutput(), self::describe($process));
    }

    public function testANormalTerminationLeavesOpenBuffers(): void
    {
        $subscriber = new ConsoleErrorSubscriber(new RuntimeErrorCaptureConfig(), new NullLogger());
        $level = $this->openNestedBuffers();

        try {
            $subscriber->onConsoleTerminate(self::terminateEvent('agent', ['--controller' => true], null));

            $this->assertSame($level + 2, ob_get_level());
            $this->assertSame('inner', ob_get_contents());
        } finally {
            $this->closeNestedBuffers($level);
        }
    }

    #[DataProvider('invocationsOutsideControllerMode')]
    public function testASignalExitLeavesOpenBuffersOutsideControllerMode(string $commandName, array $parameters): void
    {
        $subscriber = new ConsoleErrorSubscriber(new RuntimeErrorCaptureConfig(), new NullLogger());
        $level = $this->openNestedBuffers();

        try {
            $subscriber->onConsoleTerminate(self::terminateEvent($commandName, $parameters, \SIGTERM));

            $this->assertSame($level + 2, ob_get_level());
            $this->assertSame('inner', ob_get_contents());
        } finally {
            $this->closeNestedBuffers($level);
        }
    }

    public static function invocationsOutsideControllerMode(): iterable
    {
        yield 'other command with the controller option' => ['extension_agent', ['--controller' => true]];
        yield 'agent without the controller option' => ['agent', []];
        yield 'agent with the controller option explicitly false' => ['agent', ['--controller' => false]];
    }

    private function runSignalExitFixture(string $layout): Process
    {
        if (!SignalRegistry::isSupported() || !\function_exists('posix_kill') || 0 === posix_geteuid()) {
            $this->markTestSkipped('Needs pcntl signals, posix_kill() and a non-root user.');
        }

        // The fixture exits by itself, through the signal handler or after its loop; the
        // timeout is only a safety cap.
        $process = new Process(
            [\PHP_BINARY, __DIR__.'/Support/SignalExitConsoleFixture.php', $layout],
            env: ['HATFIELD_SESSION_ID' => false],
            timeout: 10,
        );
        $process->run();

        return $process;
    }

    /** Opens two nested buffers above PHPUnit's own one and returns the level before. */
    private function openNestedBuffers(): int
    {
        $level = ob_get_level();
        ob_start();
        echo 'outer';
        ob_start();
        echo 'inner';

        return $level;
    }

    private function closeNestedBuffers(int $level): void
    {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }

    private static function terminateEvent(string $commandName, array $parameters, ?int $signal): ConsoleTerminateEvent
    {
        $command = (new Command($commandName))->addOption('controller', null, InputOption::VALUE_NONE);
        // Bound like an input whose command is running, so the option's effective value is available.
        $input = new ArrayInput($parameters, $command->getDefinition());

        return new ConsoleTerminateEvent($command, $input, new NullOutput(), 143, $signal);
    }

    private static function describe(Process $process): string
    {
        return 'exit code '.$process->getExitCode()
            ."\nstdout: ".substr($process->getOutput(), 0, 200)
            ."\nstderr: ".substr($process->getErrorOutput(), 0, 200);
    }
}
