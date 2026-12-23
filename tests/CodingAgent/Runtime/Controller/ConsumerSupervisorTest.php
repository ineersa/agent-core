<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Runtime\Controller;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Runtime\Controller\ConsumerSupervisor;
use Ineersa\CodingAgent\Runtime\Exception\ZstdCodecUnavailableException;
use Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeCommand;
use Ineersa\CodingAgent\Runtime\Process\AppExecutableLocator;
use Ineersa\CodingAgent\Runtime\Process\RuntimeProcessConfig;
use Ineersa\CodingAgent\Tests\Support\ProjectDir;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * @covers \Ineersa\CodingAgent\Runtime\Controller\ConsumerSupervisor
 */
final class ConsumerSupervisorTest extends TestCase
{
    private TestLogger $logger;

    /**
     * Thesis: shutdown must SIGTERM every tracked consumer before waiting on one
     * shared grace deadline. Sequential Process::stop(grace) delays the last
     * child by the full grace and orphaned the linux-arm64 extension_agent.
     */
    public function testShutdownSignalsAllTrackedConsumersBeforeSharedGraceWait(): void
    {
        $this->logger = new TestLogger();
        $locator = $this->createStub(AppExecutableLocator::class);
        $config = new RuntimeProcessConfig($locator, __DIR__);
        $supervisor = new ConsumerSupervisor($this->logger, $config, new ToolFilterRuntimeConfig());
        $calls = new ShutdownProcessCallLog();
        $hang = new RecordingShutdownProcess('hang', $calls, exitsOnTerm: false);
        $exit = new RecordingShutdownProcess('exit', $calls, exitsOnTerm: true);

        $ref = new \ReflectionClass($supervisor);
        $consumers = $ref->getProperty('consumers');
        $consumers->setValue($supervisor, [
            'term_hang#0' => $hang,
            'term_exit#0' => $exit,
        ]);

        $supervisor->shutdownUntil(hrtime(true));

        $this->assertSame([
            'running:hang',
            'signal:hang:'.\SIGTERM,
            'running:exit',
            'signal:exit:'.\SIGTERM,
            'running:hang',
            'stop:hang:0',
            'running:exit',
            'running:hang',
            'running:exit',
        ], $calls->entries);
        $this->assertFalse($hang->isMarkedRunning());
        $this->assertFalse($exit->isMarkedRunning());
        $this->assertSame([], $this->consumerKeysRunning($supervisor), 'shutdown must clear tracked consumers');
    }

    public function testShutdownUntilEscalatesImmediatelyWhenSharedDeadlineAlreadyPassed(): void
    {
        $this->logger = new TestLogger();
        $locator = $this->createStub(AppExecutableLocator::class);
        $config = new RuntimeProcessConfig($locator, __DIR__);
        $supervisor = new ConsumerSupervisor($this->logger, $config, new ToolFilterRuntimeConfig());
        $calls = new ShutdownProcessCallLog();
        $hang = new RecordingShutdownProcess('hang', $calls, exitsOnTerm: false);

        $ref = new \ReflectionClass($supervisor);
        $consumers = $ref->getProperty('consumers');
        $consumers->setValue($supervisor, [
            'term_hang#0' => $hang,
        ]);

        $started = microtime(true);
        $supervisor->shutdownUntil(hrtime(true) - 1_000_000_000);
        $elapsed = microtime(true) - $started;

        $this->assertSame([
            'running:hang',
            'signal:hang:'.\SIGTERM,
            'running:hang',
            'stop:hang:0',
            'running:hang',
        ], $calls->entries);
        $this->assertFalse($hang->isMarkedRunning());
        $this->assertLessThan(1.0, $elapsed, 'expired shared deadline must escalate without waiting configured grace');
        $this->assertSame([], $this->consumerKeysRunning($supervisor));
    }

    public function testStderrTailByteBudgetDoesNotStartMidCodePoint(): void
    {
        $box = "\u{2500}";
        $this->assertTrue(mb_check_encoding($box, 'UTF-8'));
        $this->logger = new TestLogger();
        $locator = $this->createStub(AppExecutableLocator::class);
        $config = new RuntimeProcessConfig($locator, __DIR__);
        $supervisor = new ConsumerSupervisor($this->logger, $config, new ToolFilterRuntimeConfig());

        $method = new \ReflectionMethod(ConsumerSupervisor::class, 'appendStderrTail');
        $maxBytes = 16_384;

        // Pure 3-byte characters: a naive substr(..., -$maxBytes) starts
        // mid-codepoint because the byte budget is not divisible by three.
        $this->assertNotSame(0, $maxBytes % 3);
        $payload = str_repeat($box, (int) ceil(($maxBytes + 8) / 3)).'END';
        $this->assertTrue(mb_check_encoding($payload, 'UTF-8'));
        $method->invoke($supervisor, 'llm#0', $payload);

        $tails = (new \ReflectionProperty(ConsumerSupervisor::class, 'stderrTails'))->getValue($supervisor);
        $this->assertIsArray($tails);
        $tail = $tails['llm#0'] ?? null;
        $this->assertIsString($tail);
        $this->assertTrue(mb_check_encoding($tail, 'UTF-8'));
        $this->assertLessThanOrEqual($maxBytes, \strlen($tail));
        $this->assertStringStartsWith($box, $tail);
        $this->assertStringEndsWith('END', $tail);
        $this->assertSame(str_repeat($box, intdiv($maxBytes - 3, 3)).'END', $tail);
    }

    public function testLaunchUsesMemoryLimitNotTimeLimit(): void
    {
        $argvFile = tempnam(sys_get_temp_dir(), 'hatfield-consumer-argv-');
        $this->assertNotFalse($argvFile);

        try {
            $supervisor = $this->createSupervisor($argvFile);
            $supervisor->launch('run_control', 0);

            $process = $this->getConsumerProcess($supervisor, 'run_control#0');
            $process->wait();

            $argv = json_decode((string) file_get_contents($argvFile), true, 512, \JSON_THROW_ON_ERROR);
            $this->assertIsArray($argv);
            $this->assertContains('--memory-limit=256M', $argv);
            $this->assertContains('--keepalive=5', $argv);
            $this->assertNotContains('--sleep=0.05', $argv);
            $this->assertFalse(array_reduce($argv, static fn (bool $found, mixed $arg): bool => $found || (\is_string($arg) && str_starts_with($arg, '--sleep=')), false));
            $this->assertNotContains('--time-limit=3600', $argv);
            $this->assertContains('messenger:consume', $argv);
            $this->assertContains('run_control', $argv);
        } finally {
            @unlink($argvFile);
        }
    }

    public function testSchedulerTransportOmitsKeepalive(): void
    {
        $argvFile = tempnam(sys_get_temp_dir(), 'hatfield-consumer-argv-');
        $this->assertNotFalse($argvFile);

        try {
            $supervisor = $this->createSupervisor($argvFile);
            $supervisor->launch('scheduler_default', 0);

            $process = $this->getConsumerProcess($supervisor, 'scheduler_default#0');
            $process->wait();

            $argv = json_decode((string) file_get_contents($argvFile), true, 512, \JSON_THROW_ON_ERROR);
            $this->assertIsArray($argv);
            $this->assertContains('scheduler_default', $argv);
            $this->assertNotContains('--keepalive=5', $argv);
            $this->assertFalse(array_reduce($argv, static fn (bool $found, mixed $arg): bool => $found || (\is_string($arg) && str_starts_with($arg, '--keepalive')), false));
        } finally {
            @unlink($argvFile);
        }
    }

    public function testGracefulExitCodeZeroRecyclesImmediatelyWithoutAbandonment(): void
    {
        $argvFile = tempnam(sys_get_temp_dir(), 'hatfield-consumer-argv-');
        $this->assertNotFalse($argvFile);

        try {
            $supervisor = $this->createSupervisor($argvFile);
            $abandoned = false;
            $supervisor->onConsumerAbandoned(static function () use (&$abandoned): void {
                $abandoned = true;
            });

            $supervisor->launch('grace_transport', 2);
            $first = $this->getConsumerProcess($supervisor, 'grace_transport#2');
            $firstPid = $first->getPid();
            $first->wait();

            $supervisor->supervise();

            $this->assertFalse($abandoned, 'exit code 0 must not invoke abandonment callback');

            $running = $this->consumerKeysRunning($supervisor);
            $this->assertArrayHasKey('grace_transport#2', $running);
            $this->assertTrue($running['grace_transport#2']);

            $warningMessages = array_values(array_filter(
                $this->logger->records,
                static fn (array $record): bool => 'warning' === $record['level']
                    && str_contains($record['message'], 'exited unexpectedly'),
            ));
            $this->assertSame([], $warningMessages);

            $recycleLogs = array_values(array_filter(
                $this->logger->records,
                static fn (array $record): bool => 'info' === $record['level']
                    && 'Consumer process exited gracefully, recycling' === $record['message'],
            ));
            $this->assertCount(1, $recycleLogs);
            $this->assertSame(0, $recycleLogs[0]['context']['exit_code']);

            $second = $this->getConsumerProcess($supervisor, 'grace_transport#2');
            $this->assertNotSame($firstPid, $second->getPid());
            $second->stop(0);
        } finally {
            @unlink($argvFile);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOutputOfAnExitedConsumerIsDeliveredOnce(bool $superviseFirst): void
    {
        $argvFile = tempnam(sys_get_temp_dir(), 'hatfield-consumer-argv-');
        $this->assertNotFalse($argvFile);

        try {
            $supervisor = $this->createSupervisor($argvFile);
            $exited = new Process([\PHP_BINARY, '-r', 'echo "first\nlast\n";']);
            $exited->run();
            (new \ReflectionProperty(ConsumerSupervisor::class, 'consumers'))->setValue($supervisor, ['run_control#0' => $exited]);

            if ($superviseFirst) {
                $supervisor->supervise();
                $this->getConsumerProcess($supervisor, 'run_control#0')->wait();
            }

            $output = $this->readStdout($supervisor, 'run_control#0').$this->readStdout($supervisor, 'run_control#0');

            // A blank line may end the exited worker's stream; readers skip it.
            $this->assertSame(['first', 'last'], array_values(array_filter(explode("\n", $output))));
        } finally {
            @unlink($argvFile);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUnfinishedLineOfAnExitedConsumerDoesNotJoinItsReplacementsOutput(bool $polledBeforeSupervise): void
    {
        $argvFile = tempnam(sys_get_temp_dir(), 'hatfield-consumer-argv-');
        $this->assertNotFalse($argvFile);

        try {
            $supervisor = $this->createSupervisor($argvFile);
            $consumers = new \ReflectionProperty(ConsumerSupervisor::class, 'consumers');
            $exited = new Process([\PHP_BINARY, '-r', 'echo "whole\nunfin";']);
            $exited->run();
            $consumers->setValue($supervisor, ['run_control#0' => $exited]);

            $output = $polledBeforeSupervise ? $this->readStdout($supervisor, 'run_control#0') : '';
            $supervisor->supervise();
            $this->getConsumerProcess($supervisor, 'run_control#0')->wait();
            $replacement = new Process([\PHP_BINARY, '-r', 'echo "replacement\n";']);
            $replacement->run();
            $consumers->setValue($supervisor, ['run_control#0' => $replacement]);
            $output .= $this->readStdout($supervisor, 'run_control#0');

            $this->assertSame(['whole', 'unfin', 'replacement'], array_values(array_filter(explode("\n", $output))));
        } finally {
            @unlink($argvFile);
        }
    }

    public function testAbnormalExitUsesCrashRestartPath(): void
    {
        $argvFile = tempnam(sys_get_temp_dir(), 'hatfield-consumer-argv-');
        $this->assertNotFalse($argvFile);

        try {
            $supervisor = $this->createSupervisor($argvFile, exitCode: 2);
            $supervisor->launch('crash_transport', 0);
            $process = $this->getConsumerProcess($supervisor, 'crash_transport#0');
            $process->wait();

            $supervisor->supervise();

            $warnings = array_values(array_filter(
                $this->logger->records,
                static fn (array $record): bool => 'warning' === $record['level']
                    && 'Consumer process exited unexpectedly' === $record['message'],
            ));
            $this->assertCount(1, $warnings);
            $this->assertSame(2, $warnings[0]['context']['exit_code']);

            $restartLogs = array_values(array_filter(
                $this->logger->records,
                static fn (array $record): bool => 'info' === $record['level']
                    && 'Restarting consumer with backoff' === $record['message'],
            ));
            $this->assertCount(1, $restartLogs);
        } finally {
            @unlink($argvFile);
        }
    }

    public function testLlmCodecUnavailableExitIsAbandonedAtOnceWithTheCodecReason(): void
    {
        $argvFile = tempnam(sys_get_temp_dir(), 'hatfield-consumer-argv-');
        $this->assertNotFalse($argvFile);

        try {
            $supervisor = $this->createSupervisor($argvFile, exitCode: LlmFiberConsumeCommand::EXIT_ZSTD_CODEC_UNAVAILABLE);
            $abandoned = [];
            $supervisor->onConsumerAbandoned(static function (string $key, string $transport, string $error) use (&$abandoned): void {
                $abandoned[] = [$key, $transport, $error];
            });
            $supervisor->launch('llm', 0);
            $this->getConsumerProcess($supervisor, 'llm#0')->wait();

            $supervisor->supervise();

            $this->assertSame([[
                'llm#0',
                'llm',
                'LLM consumer stopped: transport=llm key=llm#0. '.ZstdCodecUnavailableException::MESSAGE,
            ]], $abandoned);
            $this->assertSame([], $this->consumerKeysRunning($supervisor));
            $records = array_values(array_filter(
                $this->logger->records,
                static fn (array $record): bool => 'consumer.zstd_codec_unavailable' === ($record['context']['event_type'] ?? null),
            ));
            $this->assertCount(1, $records);
            $this->assertSame('critical', $records[0]['level']);
            $this->assertSame(ZstdCodecUnavailableException::MESSAGE, $records[0]['context']['error']);
            $this->assertSame([], array_filter(
                $this->logger->records,
                static fn (array $record): bool => 'Restarting consumer with backoff' === $record['message'],
            ));
        } finally {
            @unlink($argvFile);
        }
    }

    public function testCodecUnavailableExitCodeFromAnotherTransportKeepsTheRestartPolicy(): void
    {
        $argvFile = tempnam(sys_get_temp_dir(), 'hatfield-consumer-argv-');
        $this->assertNotFalse($argvFile);

        try {
            $supervisor = $this->createSupervisor($argvFile, exitCode: LlmFiberConsumeCommand::EXIT_ZSTD_CODEC_UNAVAILABLE);
            $abandoned = false;
            $supervisor->onConsumerAbandoned(static function () use (&$abandoned): void {
                $abandoned = true;
            });
            $supervisor->launch('tool', 0);
            $this->getConsumerProcess($supervisor, 'tool#0')->wait();

            $supervisor->supervise();

            $this->assertFalse($abandoned);
            $this->assertCount(1, array_filter(
                $this->logger->records,
                static fn (array $record): bool => 'Restarting consumer with backoff' === $record['message'],
            ));
        } finally {
            @unlink($argvFile);
        }
    }

    public function testLaunchLlmUsesFiberConsumeCommand(): void
    {
        $argvFile = tempnam(sys_get_temp_dir(), 'hatfield-consumer-llm-pool-');
        $this->assertNotFalse($argvFile);

        try {
            $supervisor = $this->createSupervisor($argvFile);
            $supervisor->launch('llm', 0);

            $process = $this->getConsumerProcess($supervisor, 'llm#0');
            $process->wait();

            $argv = json_decode((string) file_get_contents($argvFile), true, 512, \JSON_THROW_ON_ERROR);
            $this->assertIsArray($argv);
            $this->assertContains('hatfield:messenger:consume-llm', $argv);
            $this->assertNotContains('messenger:consume', $argv);
            $this->assertNotContains('llm', $argv);
            $this->assertContains('--memory-limit=256M', $argv);
            $this->assertContains('--keepalive=5', $argv);
            $this->assertFalse(array_reduce($argv, static fn (bool $found, mixed $arg): bool => $found || (\is_string($arg) && str_starts_with($arg, '--sleep=')), false));

            $running = $this->consumerKeysRunning($supervisor);
            $this->assertSame(['llm#0'], array_keys($running));
        } finally {
            @unlink($argvFile);
        }
    }

    /**
     * Thesis: a consumer launched in place of one that ended is a new process, which keeps nothing the one before
     * it held. Whoever in the controller keeps what such a process needs again is told of every launch.
     */
    public function testALaunchIsToldToWhoeverAskedForItWithItsTransport(): void
    {
        $argvFile = tempnam(sys_get_temp_dir(), 'hatfield-consumer-relaunched-');
        $this->assertNotFalse($argvFile);

        try {
            $supervisor = $this->createSupervisor($argvFile);
            $told = [];
            $found = [];
            $supervisor->onConsumerLaunched(static function (string $transportName) use ($supervisor, &$told, &$found): void {
                $told[] = $transportName;
                // What the controller sends again reaches the process through the supervisor: by then it is the
                // supervisor's.
                $consumers = (new \ReflectionClass($supervisor))->getProperty('consumers')->getValue($supervisor);
                $found[] = $consumers['mcp#0'] ?? null;
            });

            $supervisor->launch('mcp', 0);
            $this->getConsumerProcess($supervisor, 'mcp#0')->wait();
            // The stand-in exited as soon as it was launched; the next check launches one in its place.
            $supervisor->supervise();
            $this->getConsumerProcess($supervisor, 'mcp#0')->wait();

            $this->assertSame(['mcp', 'mcp'], $told);
            [$first, $second] = $found;
            $this->assertInstanceOf(Process::class, $first, 'The first launch is told once its consumer is the supervisor\'s');
            $this->assertInstanceOf(Process::class, $second, 'A launch in place of it is told once the new consumer is the supervisor\'s');
            $this->assertNotSame($first, $second, 'And it is the new process, not the one it replaced');
        } finally {
            @unlink($argvFile);
        }
    }

    /**
     * Thesis: workers receive the controller's tool filters only through HATFIELD_TOOLS*,
     * and ExtensionLoaderSubscriber applies them only to WORKER_COMMANDS. A command
     * launched for any transport outside that list would silently run unfiltered.
     */
    public function testEveryLaunchedConsumerCommandAppliesInheritedToolFilters(): void
    {
        // Every transport HeadlessController launches.
        foreach (['run_control', 'llm', 'tool', 'scheduler_default', 'mcp', 'extension_agent'] as $transport) {
            $argvFile = tempnam(sys_get_temp_dir(), 'hatfield-consumer-command-');
            $this->assertNotFalse($argvFile);

            try {
                $supervisor = $this->createSupervisor($argvFile);
                $supervisor->launch($transport, 0);
                $this->getConsumerProcess($supervisor, $transport.'#0')->wait();

                $argv = json_decode((string) file_get_contents($argvFile), true, 512, \JSON_THROW_ON_ERROR);
                $this->assertIsArray($argv);
                // argv[0] is the capture script standing in for the Hatfield executable.
                $this->assertContains($argv[1] ?? null, ConsumerSupervisor::WORKER_COMMANDS, $transport);
            } finally {
                @unlink($argvFile);
            }
        }
    }

    /**
     * A direct controller stores CLI filters in memory, not getenv(). Every fresh
     * consumer (including replacements and the agent worker that owns child runs)
     * must get that configuration before building provider metadata or executing calls.
     */
    #[TestWith(['', 'bash'])]
    #[TestWith(['read', ''])]
    public function testCliFiltersReachProviderMetadataAndExecutionInEveryConsumer(string $allowed, string $excluded): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('consumer-tool-filters');
        $script = $directory.'/consumer.php';
        $this->assertSame($directory, realpath($directory));
        $this->assertFileDoesNotExist($script);
        $source = <<<'PHP'
<?php
require %s;
$filters = new \Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig();
$filters->hydrateFromEnvironment();
$registry = new \Ineersa\CodingAgent\Tool\ToolRegistry();
foreach (['bash', 'read'] as $name) {
    $registry->registerTool($name, $name, new class {
        public function __invoke(): string { return 'executed'; }
    }, $name, ['type' => 'object', 'properties' => []]);
}
$filters->applyToRegistry($registry);
$toolbox = new \Ineersa\CodingAgent\Tool\RegistryBackedToolbox(
    $registry,
    new \Symfony\AI\Agent\Toolbox\ToolCallArgumentResolver(),
    \Ineersa\CodingAgent\Tests\Tool\Support\NativeToolSchemaProbe::schemaFactory(),
);
try {
    $result = $toolbox->execute(new \Symfony\AI\Platform\Result\ToolCall('excluded-call', 'bash', []));
    $execution = $result->getResult();
} catch (\Symfony\AI\Agent\Toolbox\Exception\ToolNotFoundException $e) {
    $execution = $e->getMessage();
}
echo json_encode([
    'tools' => array_map(static fn ($tool) => $tool->getName(), $toolbox->getTools()),
    'execution' => $execution,
    'env' => $filters->processEnv(),
], JSON_THROW_ON_ERROR);
PHP;
        file_put_contents($script, \sprintf($source, var_export(ProjectDir::get().'/vendor/autoload.php', true)));
        $locator = $this->createStub(AppExecutableLocator::class);
        $locator->method('command')->willReturn([\PHP_BINARY, $script]);
        $filters = new ToolFilterRuntimeConfig(ToolSurfaceModeEnum::Direct);
        $filters->tools = $allowed;
        $filters->toolsExcluded = $excluded;
        $supervisor = new ConsumerSupervisor(new TestLogger(), new RuntimeProcessConfig($locator, $directory), $filters);
        try {
            foreach (['run_control', 'llm', 'tool', 'scheduler_default', 'mcp', 'extension_agent'] as $transport) {
                // Relaunch deterministically after exit: no backoff clock or polling.
                for ($launch = 0; $launch < 2; ++$launch) {
                    $supervisor->launch($transport);
                    $process = $this->getConsumerProcess($supervisor, $transport.'#0');
                    $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                    $result = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
                    $this->assertSame(['read'], $result['tools'], $transport);
                    $this->assertStringContainsString('bash', $result['execution']);
                    $this->assertNotSame('executed', $result['execution']);
                    $this->assertSame($filters->processEnv(), $result['env']);
                }
            }
        } finally {
            $supervisor->shutdownUntil(hrtime(true));
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    private function readStdout(ConsumerSupervisor $supervisor, string $expectedKey): string
    {
        $output = '';
        foreach ($supervisor->readIncrementalStdoutByConsumer() as $key => $chunk) {
            $this->assertSame($expectedKey, $key);
            $output .= $chunk;
        }

        return $output;
    }

    private function createSupervisor(string $argvCaptureFile, int $exitCode = 0): ConsumerSupervisor
    {
        $this->logger = new TestLogger();
        $locator = $this->createStub(AppExecutableLocator::class);
        $script = $this->createArgvCaptureScript($argvCaptureFile, $exitCode);
        $locator->method('path')->willReturn($script);
        $locator->method('command')->willReturn(['php', $script]);
        $config = new RuntimeProcessConfig($locator, sys_get_temp_dir());

        return new ConsumerSupervisor($this->logger, $config, new ToolFilterRuntimeConfig());
    }

    private function createArgvCaptureScript(string $argvCaptureFile, int $exitCode): string
    {
        $script = tempnam(sys_get_temp_dir(), 'hatfield-consumer-launcher-');
        $this->assertNotFalse($script);

        $payload = <<<'PHP'
<?php
file_put_contents(%s, json_encode($argv, JSON_THROW_ON_ERROR));
exit(%d);
PHP;

        file_put_contents($script, \sprintf($payload, var_export($argvCaptureFile, true), $exitCode));

        return $script;
    }

    /**
     * @return array<string, bool>
     */
    private function consumerKeysRunning(ConsumerSupervisor $supervisor): array
    {
        $ref = new \ReflectionClass($supervisor);
        $prop = $ref->getProperty('consumers');
        /** @var array<string, Process> $consumers */
        $consumers = $prop->getValue($supervisor);
        $running = [];
        foreach ($consumers as $key => $process) {
            $running[$key] = $process->isRunning();
        }

        return $running;
    }

    private function getConsumerProcess(ConsumerSupervisor $supervisor, string $key): Process
    {
        $ref = new \ReflectionClass($supervisor);
        $prop = $ref->getProperty('consumers');
        /** @var array<string, Process> $consumers */
        $consumers = $prop->getValue($supervisor);
        $this->assertArrayHasKey($key, $consumers);

        return $consumers[$key];
    }
}

final class ShutdownProcessCallLog
{
    /** @var list<string> */
    public array $entries = [];
}

/** Deterministic process double for proving shutdown ordering without scheduler timing. */
final class RecordingShutdownProcess extends Process
{
    private bool $initialized = false;
    private bool $running = false;

    public function __construct(
        private readonly string $name,
        private readonly ShutdownProcessCallLog $calls,
        private readonly bool $exitsOnTerm,
    ) {
        parent::__construct([\PHP_BINARY, '-r', '']);
        $this->running = true;
        $this->initialized = true;
    }

    public function isRunning(): bool
    {
        if (!$this->initialized) {
            return false;
        }

        $this->calls->entries[] = 'running:'.$this->name;

        return $this->running;
    }

    public function signal(int $signal): static
    {
        $this->calls->entries[] = \sprintf('signal:%s:%d', $this->name, $signal);
        if ($this->exitsOnTerm && \SIGTERM === $signal) {
            $this->running = false;
        }

        return $this;
    }

    public function stop(float $timeout = 10, ?int $signal = null): int
    {
        $this->calls->entries[] = \sprintf('stop:%s:%g', $this->name, $timeout);
        $this->running = false;

        return 0;
    }

    public function getPid(): int
    {
        return 'hang' === $this->name ? 101 : 102;
    }

    public function isMarkedRunning(): bool
    {
        return $this->running;
    }
}
