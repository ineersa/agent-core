<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\CLI;

use Ineersa\CodingAgent\Tests\Support\AgentTestExecutable;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * CLI entrypoint UX: default command is agent; framework commands stay callable
 * but are hidden from normal list output.
 *
 * Layer: subprocess against source bin/console (no TUI launch / no hang risk).
 * Thesis: --help with no command describes agent; list keeps Hatfield surface
 * and omits framework commands; messenger:consume remains resolvable by name.
 */
final class ConsoleEntrypointUxTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = TestDirectoryIsolation::createProjectTempDir('console-entrypoint');
        TestDirectoryIsolation::createHatfieldTree($this->projectDir);
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->projectDir);
    }

    #[Test]
    public function defaultHelpTargetsAgentAndListHidesFrameworkCommands(): void
    {
        $help = $this->runConsole(['--help']);
        $this->assertSame(0, $help->getExitCode(), $help->getErrorOutput().$help->getOutput());
        $helpOut = $help->getOutput().$help->getErrorOutput();
        $this->assertStringContainsString('Launch an interactive Hatfield coding-agent session', $helpOut);
        $this->assertStringContainsString('hatfield', $helpOut);
        $this->assertStringContainsString('hatfield list', $helpOut);
        $this->assertStringContainsString('hatfield help <command>', $helpOut);
        $this->assertStringContainsString('--controller', $helpOut);
        $this->assertStringNotContainsString('list [options]', $helpOut);
        $this->assertStringNotContainsString('display help for the list command', $helpOut);
        $this->assertStringContainsString('display help for the agent command', $helpOut);

        $list = $this->runConsole(['list', '--raw']);
        $this->assertSame(0, $list->getExitCode(), $list->getErrorOutput().$list->getOutput());
        $listOut = $list->getOutput();
        $humanList = $this->runConsole(['list']);
        Assert::assertSame(0, $humanList->getExitCode(), $humanList->getErrorOutput());
        Assert::assertMatchesRegularExpression('/^\s+session:list\s/m', $humanList->getOutput());

        foreach ([
            'agent',
            'agents:init',
            'auth:chatgpt',
            'auth:grok',
            'mcp:auth',
            'mcp:logout',
            'setup',
            'providers:update',
            'completion:file-index:refresh',
            'session:cache:inspect',
            'session:list',
            'help',
            'list',
            'completion',
        ] as $command) {
            $this->assertMatchesRegularExpression(
                '/^'.preg_quote($command, '/').'\b/m',
                $listOut,
                \sprintf('Visible command %s must appear in list --raw.', $command),
            );
        }

        foreach (['cache:clear', 'debug:container', 'doctrine:migrations:migrate', 'messenger:consume', 'providers:setup', 'extensions:setup'] as $hidden) {
            $this->assertDoesNotMatchRegularExpression(
                '/^'.preg_quote($hidden, '/').'\b/m',
                $listOut,
                \sprintf('Framework command %s must be hidden from list --raw.', $hidden),
            );
        }
    }

    #[Test]
    public function hiddenMessengerConsumeRemainsCallableByName(): void
    {
        $process = $this->runConsole(['messenger:consume', '--help']);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $out = $process->getOutput().$process->getErrorOutput();
        $this->assertStringContainsString('messenger:consume', $out);
        $this->assertStringContainsString('Consume messages', $out);
    }

    #[Test]
    public function chatgptPackageCommandUsesIsolatedHatfieldStorage(): void
    {
        $process = $this->runConsole(['auth:chatgpt', 'refresh', '--no-interaction']);

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $output = $process->getOutput().$process->getErrorOutput();
        $this->assertStringContainsString('ChatGPT is not connected. Run auth:chatgpt login.', $output);
    }

    /** The catalog warning is logged while the configuration the log handler depends on is still being built. */
    #[Test]
    public function brokenUserAiCatalogIsLoggedWithoutBreakingTheCommand(): void
    {
        $catalogPath = $this->projectDir.'/home/.hatfield/ai-catalog.yaml';
        TestDirectoryIsolation::ensureDirectory(\dirname($catalogPath));
        file_put_contents($catalogPath, "version: 1\nproviders:\n    zai: {label: [\n");

        $process = $this->runConsole(['auth:chatgpt', 'refresh', '--no-interaction']);

        $output = $process->getOutput().$process->getErrorOutput();
        $this->assertStringContainsString('ChatGPT is not connected. Run auth:chatgpt login.', $output);
        $logs = glob($this->projectDir.'/.hatfield/logs/agent-*.log') ?: [];
        $this->assertCount(1, $logs, $output);
        $log = (string) file_get_contents($logs[0]);
        $this->assertSame(1, substr_count($log, 'ai_catalog.user_copy_invalid'), $log);
        $this->assertStringContainsString('Malformed inline YAML string', $log);

        $update = $this->runConsole(['providers:update', '--no-interaction']);

        $this->assertSame(1, $update->getExitCode(), $update->getErrorOutput().$update->getOutput());
        $this->assertStringContainsString('MalformedinlineYAMLstring', (string) preg_replace('/\s+/', '', $update->getOutput()));
        $this->assertStringEqualsFile($catalogPath, "version: 1\nproviders:\n    zai: {label: [\n");
    }

    #[Test]
    public function obsoleteCodexCommandIsNotRegistered(): void
    {
        $process = $this->runConsole(['auth:codex', '--help']);

        $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertStringContainsString('Command "auth:codex" is not defined.', $process->getOutput().$process->getErrorOutput());
    }

    #[Test]
    public function cwdLikeServerArgumentAfterDelimiterDoesNotChangeWorkingDirectory(): void
    {
        $server = '--cwd='.$this->projectDir.'/nonexistent';
        $process = $this->runConsole(['mcp:auth', '--machine-output', '--', $server]);
        $this->assertSame(1, $process->getExitCode());
        $this->assertSame(['type' => 'result', 'success' => false, 'message' => 'Unknown or disabled MCP server: '.$server], json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<string> $args
     */
    private function runConsole(array $args): Process
    {
        $cmd = array_merge(AgentTestExecutable::sourceConsoleCommand(), $args);
        $process = new Process(
            $cmd,
            cwd: $this->projectDir,
            env: [
                'APP_ENV' => 'prod',
                'APP_DEBUG' => '0',
                'HOME' => $this->projectDir.'/home',
                'HATFIELD_CACHE_DIR' => $this->projectDir.'/.hatfield/cache',
            ],
        );
        $process->setTimeout(30.0);
        $process->run();

        return $process;
    }
}
