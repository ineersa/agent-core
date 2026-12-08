<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Extension;

use Ineersa\CodingAgent\Runtime\Messenger\LlmFiberConsumeCommand;
use Ineersa\CodingAgent\Tests\Support\AgentTestExecutable;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Layer: subprocess against source bin/console.
 * Thesis: HATFIELD_TOOLS* exported by an enclosing session do not stop an unrelated
 * console command; a worker command still applies them and refuses an unknown name.
 */
final class InheritedToolFiltersConsoleTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = TestDirectoryIsolation::createProjectTempDir('inherited-tool-filters');
        TestDirectoryIsolation::createHatfieldTree($this->projectDir);
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->projectDir);
    }

    public function testAnUnrelatedCommandRunsWithInheritedFiltersNamingUnknownTools(): void
    {
        // As an installed v0.1.6 session exports them: fork no longer exists.
        $process = $this->runConsole(['doctrine:migrations:migrate', '--no-interaction'], 'nonexistent', 'fork');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
    }

    public function testAWorkerCommandRefusesAnUnknownInheritedToolName(): void
    {
        $process = $this->runConsole([LlmFiberConsumeCommand::NAME, '--transport=llm'], 'nonexistent', '');

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString('Unknown tool name in allowlist: "nonexistent".', $process->getErrorOutput().$process->getOutput());
    }

    /** @param list<string> $args */
    private function runConsole(array $args, string $tools, string $toolsExcluded): Process
    {
        $process = new Process(
            [...AgentTestExecutable::sourceConsoleCommand(), ...$args],
            cwd: $this->projectDir,
            env: [
                'APP_ENV' => 'prod',
                'APP_DEBUG' => '0',
                'HOME' => $this->projectDir.'/home',
                'HATFIELD_CACHE_DIR' => $this->projectDir.'/.hatfield/cache',
                'HATFIELD_TOOLS' => $tools,
                'HATFIELD_TOOLS_EXCLUDED' => $toolsExcluded,
            ],
        );
        $process->setTimeout(30.0);
        $process->run();

        return $process;
    }
}
