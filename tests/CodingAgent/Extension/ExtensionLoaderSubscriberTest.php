<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Extension\ExtensionLoaderSubscriber;
use Ineersa\CodingAgent\Extension\ExtensionManager;
use Ineersa\CodingAgent\Runtime\Controller\ConsumerSupervisor;
use Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeCommand;
use Ineersa\CodingAgent\Tests\Support\AgentTestExecutable;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Process;

/**
 * Thesis: a session exports HATFIELD_TOOLS* into every bash command it runs, so only the
 * worker commands a controller starts apply them; any other command ignores them.
 */
final class ExtensionLoaderSubscriberTest extends PerMethodIsolatedKernelTestCase
{
    private ToolRegistry $registry;

    private ToolFilterRuntimeConfig $filter;

    /** @var array<string, string|false> */
    private array $previousEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['HATFIELD_TOOLS', 'HATFIELD_TOOLS_EXCLUDED'] as $name) {
            $this->previousEnvironment[$name] = getenv($name);
        }
        $this->registry = new ToolRegistry();
        foreach (['read', 'bash'] as $name) {
            $this->registry->registerTool(name: $name, description: $name, handler: new class {}, promptLine: $name);
        }
        // Code mode enabled: no tool is excluded by settings, so the registry needs no code_mode tool.
        $this->filter = new ToolFilterRuntimeConfig(new CodeModeConfig(enabled: true));
    }

    protected function tearDown(): void
    {
        foreach ($this->previousEnvironment as $name => $value) {
            putenv(false === $value ? $name : $name.'='.$value);
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function workerCommands(): iterable
    {
        foreach (ConsumerSupervisor::WORKER_COMMANDS as $name) {
            yield $name => [$name];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function otherCommands(): iterable
    {
        foreach (['agent', 'acp', 'doctrine:migrations:migrate', 'cache:clear', 'sqlite-queue:broker', 'mcp:auth'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('workerCommands')]
    public function testAWorkerAppliesTheFiltersItsControllerPassedInTheEnvironment(string $command): void
    {
        $this->inherit('read', 'bash');

        $this->dispatch($command);

        $this->assertSame(['read'], $this->registry->activeToolNames());
    }

    #[DataProvider('workerCommands')]
    public function testAWorkerGivenAnUnknownToolNameFailsLoudly(string $command): void
    {
        $this->inherit('nonexistent', '');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown tool name in allowlist: "nonexistent".');
        $this->dispatch($command);
    }

    #[DataProvider('otherCommands')]
    public function testAnyOtherCommandIgnoresInheritedFiltersNamingUnknownTools(string $command): void
    {
        // As an installed v0.1.6 session exports them: fork no longer exists.
        $this->inherit('nonexistent', 'fork');

        $this->dispatch($command);

        $this->assertSame(['read', 'bash'], $this->registry->activeToolNames());
        $this->assertSame('', $this->filter->tools);
        $this->assertSame('', $this->filter->toolsExcluded);
    }

    public function testAnyCommandHidesTheToolsSettingsDisable(): void
    {
        // Setup lists the registry's tools for agent definitions and never runs AgentStartup.
        $this->registry->registerTool(name: CodeModeTool::NAME, description: 'code', handler: new class {}, promptLine: 'code');
        $this->filter = new ToolFilterRuntimeConfig(new CodeModeConfig(enabled: false));
        $this->inherit('', '');

        $this->dispatch('setup');

        $this->assertSame(['read', 'bash'], $this->registry->activeToolNames());
    }

    public function testANestedAgentStartsWithItsOwnFiltersWhatEverItInherited(): void
    {
        $this->inherit('nonexistent', 'fork');

        $this->dispatch('agent');
        // AgentStartup then applies the command's own --tools / --tools-excluded.
        $this->filter->applyFromCli('bash', '', $this->registry);

        $this->assertSame(['bash'], $this->registry->activeToolNames());
        $this->assertSame('bash', $this->filter->processEnv()['HATFIELD_TOOLS']);
    }

    /** Subprocess against source bin/console: the issue's reproduction. */
    public function testAnUnrelatedConsoleProcessRunsWithInheritedFiltersNamingUnknownTools(): void
    {
        $process = $this->runConsole(['doctrine:migrations:migrate', '--no-interaction'], 'nonexistent', 'fork');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
    }

    public function testAWorkerConsoleProcessRefusesAnUnknownInheritedToolName(): void
    {
        $process = $this->runConsole([LlmFiberConsumeCommand::NAME, '--transport=llm'], 'nonexistent', '');

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString('Unknown tool name in allowlist: "nonexistent".', $process->getErrorOutput().$process->getOutput());
    }

    private function inherit(string $tools, string $toolsExcluded): void
    {
        putenv('HATFIELD_TOOLS='.$tools);
        putenv('HATFIELD_TOOLS_EXCLUDED='.$toolsExcluded);
    }

    private function dispatch(string $commandName): void
    {
        $subscriber = new ExtensionLoaderSubscriber(
            self::getContainer()->get(ExtensionManager::class),
            $this->filter,
            $this->registry,
            new NullLogger(),
        );
        $subscriber->onConsoleCommand(new ConsoleCommandEvent(new Command($commandName), new ArrayInput([]), new NullOutput()));
    }

    /** @param list<string> $args */
    private function runConsole(array $args, string $tools, string $toolsExcluded): Process
    {
        $projectDir = TestDirectoryIsolation::createProjectTempDir('inherited-tool-filters');
        TestDirectoryIsolation::createHatfieldTree($projectDir);
        try {
            $process = new Process(
                [...AgentTestExecutable::sourceConsoleCommand(), ...$args],
                cwd: $projectDir,
                env: [
                    'APP_ENV' => 'prod',
                    'APP_DEBUG' => '0',
                    // Not a worker of an enclosing session: keep its ownership tag off this process.
                    'HATFIELD_SESSION_ID' => false,
                    'HOME' => $projectDir.'/home',
                    'HATFIELD_CACHE_DIR' => $projectDir.'/.hatfield/cache',
                    'HATFIELD_TOOLS' => $tools,
                    'HATFIELD_TOOLS_EXCLUDED' => $toolsExcluded,
                ],
            );
            $process->setTimeout(30.0);
            $process->run();

            return $process;
        } finally {
            TestDirectoryIsolation::removeDirectory($projectDir);
        }
    }
}
