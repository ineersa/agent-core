<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\TaskWorkflow\Tests;

use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\HatfieldExt\TaskWorkflow\Tests\Support\WorkspaceFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Covers claude/bin/task-workflow-mcp, the plugin's stdio entry point.
 */
final class TaskWorkflowMcpLauncherTest extends TestCase
{
    public function testRefusesUnexpandedOrRelativeDataDirectoryWithoutInstallingIntoCwd(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('mcp-launcher');
        try {
            $this->assertSame($directory, realpath($directory));
            foreach (['${CLAUDE_PLUGIN_DATA}', 'relative/data', ''] as $dataDir) {
                $process = new Process(
                    [\PHP_BINARY, $this->launcherPath()],
                    $directory,
                    $this->isolatedEnv([
                        'CLAUDE_PLUGIN_DATA' => $dataDir,
                        'CLAUDE_PROJECT_DIR' => $directory,
                    ]),
                    '',
                    10.0,
                );
                $process->run();

                $this->assertSame(1, $process->getExitCode(), $dataDir);
                $this->assertStringContainsString('CLAUDE_PLUGIN_DATA must be an absolute path', $process->getErrorOutput());
                $this->assertSame('', $process->getOutput());
                $this->assertSame([], array_values(array_diff((array) scandir($directory), ['.', '..'])));
            }
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testRefusesUnexpandedOrRelativePluginDataWithoutInstallingIntoCwd(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('mcp-launcher-agy-data');
        try {
            $this->assertSame($directory, realpath($directory));
            foreach (['${PLUGIN_DATA}', 'relative/data', ''] as $dataDir) {
                $process = new Process(
                    [\PHP_BINARY, $this->launcherPath()],
                    $directory,
                    $this->isolatedEnv([
                        'PLUGIN_ROOT' => $this->pluginRoot(),
                        'PLUGIN_DATA' => $dataDir,
                        'PWD' => $directory,
                    ]),
                    '',
                    10.0,
                );
                $process->run();

                $this->assertSame(1, $process->getExitCode(), $dataDir);
                $this->assertStringContainsString('PLUGIN_DATA must be an absolute path', $process->getErrorOutput());
                $this->assertSame('', $process->getOutput());
                $this->assertSame([], array_values(array_diff((array) scandir($directory), ['.', '..'])));
            }
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testRefusesInvalidProjectDirOptionAndUnresolvedAgyDirectory(): void
    {
        $directory = TestDirectoryIsolation::createProjectTempDir('mcp-launcher-agy-dir');
        try {
            $this->assertSame($directory, realpath($directory));
            $cases = [
                'missing value' => [['--project-dir'], '--project-dir requires an absolute directory path'],
                'relative value' => [['--project-dir', 'relative/path'], '--project-dir must be an absolute path'],
                'unexpanded variable' => [['--project-dir=${workspaceFolder}'], '--project-dir must be an absolute path'],
                'missing directory' => [['--project-dir', $directory.'/does-not-exist'], '--project-dir is not a directory'],
            ];
            foreach ($cases as $label => [$args, $expectedError]) {
                $process = new Process(
                    [\PHP_BINARY, $this->launcherPath(), ...$args],
                    $directory,
                    $this->isolatedEnv([
                        'PLUGIN_ROOT' => $this->pluginRoot(),
                        'PLUGIN_DATA' => $directory,
                    ]),
                    '',
                    10.0,
                );
                $process->run();

                $this->assertSame(1, $process->getExitCode(), $label);
                $this->assertStringContainsString($expectedError, $process->getErrorOutput(), $label);
                $this->assertSame('', $process->getOutput(), $label);
            }

            // When AGY spawns the server with cwd=PLUGIN_ROOT and PWD also equals PLUGIN_ROOT,
            // never mistake the plugin directory for the user's project directory.
            $process = new Process(
                [\PHP_BINARY, $this->launcherPath()],
                $this->pluginRoot(),
                $this->isolatedEnv([
                    'PLUGIN_ROOT' => $this->pluginRoot(),
                    'PLUGIN_DATA' => $directory,
                    'PWD' => $this->pluginRoot(),
                ]),
                '',
                10.0,
            );
            $process->run();

            $this->assertSame(1, $process->getExitCode());
            $this->assertStringContainsString('cannot determine project directory', $process->getErrorOutput());
            $this->assertSame('', $process->getOutput());
        } finally {
            TestDirectoryIsolation::removeDirectory($directory);
        }
    }

    public function testServesMcpOverStdioForAgyInstalledPluginUsingPwd(): void
    {
        $workspace = new WorkspaceFixture();
        $dataDir = TestDirectoryIsolation::createProjectTempDir('mcp-launcher-data');
        try {
            $this->assertSame($workspace->root, realpath($workspace->root));
            $this->assertSame($dataDir, realpath($dataDir));
            mkdir($workspace->root.'/.hatfield');
            file_put_contents($workspace->root.'/.hatfield/settings.yaml', "extensions:\n    settings:\n        task_workflow:\n            repository: acme/project\n");
            $this->stagePrebuiltInstall($dataDir);

            // AGY launches plugin stdio servers with cwd=PLUGIN_ROOT and PWD=<workspace>.
            $responses = $this->runLauncher(
                $this->pluginRoot(),
                $this->isolatedEnv([
                    'HOME' => $workspace->directory,
                    'PLUGIN_ROOT' => $this->pluginRoot(),
                    'PLUGIN_DATA' => $dataDir,
                    'PWD' => $workspace->root,
                ]),
            );

            $manifest = json_decode((string) file_get_contents($this->pluginRoot().'/plugin.json'), true, flags: \JSON_THROW_ON_ERROR);
            $this->assertSame('task-workflow', $responses[1]['result']['serverInfo']['name']);
            $this->assertSame($manifest['version'], $responses[1]['result']['serverInfo']['version']);
            $this->assertStringContainsString('acme/project', $responses[1]['result']['instructions']);
            $tools = array_column($responses[2]['result']['tools'], 'name');
            $this->assertSame(['task_list', 'create_task', 'read_task', 'update_task', 'move_task', 'run_command'], $tools);
        } finally {
            TestDirectoryIsolation::removeDirectory($dataDir);
            $workspace->close();
        }
    }

    public function testUsesAntigravityAppDataDirWhenWorkspaceLocalPluginHasNoPluginData(): void
    {
        $workspace = new WorkspaceFixture();
        $appDataDir = TestDirectoryIsolation::createProjectTempDir('mcp-launcher-appdata');
        try {
            $this->assertSame($workspace->root, realpath($workspace->root));
            $this->assertSame($appDataDir, realpath($appDataDir));
            mkdir($workspace->root.'/.hatfield');
            file_put_contents($workspace->root.'/.hatfield/settings.yaml', "extensions:\n    settings:\n        task_workflow:\n            repository: acme/local\n");
            $this->stagePrebuiltInstall($appDataDir.'/plugin-data/task-workflow');

            $responses = $this->runLauncher(
                $this->pluginRoot(),
                $this->isolatedEnv([
                    'HOME' => $workspace->directory,
                    'PLUGIN_ROOT' => $this->pluginRoot(),
                    'ANTIGRAVITY_APP_DATA_DIR' => $appDataDir,
                    'PWD' => $workspace->root,
                ]),
            );

            $this->assertStringContainsString('acme/local', $responses[1]['result']['instructions']);
            $this->assertNotEmpty($responses[2]['result']['tools']);
        } finally {
            TestDirectoryIsolation::removeDirectory($appDataDir);
            $workspace->close();
        }
    }

    public function testProjectDirOptionOverridesPwdAndAllowsNonGitDirectory(): void
    {
        $nonGitDir = TestDirectoryIsolation::createOsTempDir('mcp-launcher-nongit-');
        $dataDir = TestDirectoryIsolation::createProjectTempDir('mcp-launcher-nongit-data');
        try {
            $this->assertSame($nonGitDir, realpath($nonGitDir));
            $this->assertSame($dataDir, realpath($dataDir));
            $this->stagePrebuiltInstall($dataDir);

            $responses = $this->runLauncher(
                $this->pluginRoot(),
                $this->isolatedEnv([
                    'HOME' => $nonGitDir,
                    'PLUGIN_ROOT' => $this->pluginRoot(),
                    'PLUGIN_DATA' => $dataDir,
                    'PWD' => $this->pluginRoot(),
                ]),
                ['--project-dir='.$nonGitDir],
            );

            $this->assertStringContainsString('unavailable for this directory', $responses[1]['result']['instructions']);
            $this->assertSame([], $responses[2]['result']['tools']);
        } finally {
            TestDirectoryIsolation::removeDirectory($dataDir);
            TestDirectoryIsolation::removeDirectory($nonGitDir);
        }
    }

    private function pluginRoot(): string
    {
        return \dirname(__DIR__);
    }

    private function launcherPath(): string
    {
        return $this->pluginRoot().'/claude/bin/task-workflow-mcp';
    }

    /**
     * @param array<string, string|false> $overrides
     *
     * @return array<string, string|false>
     */
    private function isolatedEnv(array $overrides): array
    {
        return [
            'PLUGIN_ROOT' => false,
            'PLUGIN_DATA' => false,
            'CLAUDE_PLUGIN_DATA' => false,
            'CLAUDE_PROJECT_DIR' => false,
            'ANTIGRAVITY_APP_DATA_DIR' => false,
            'COMPOSER_BINARY' => '/nonexistent/composer',
            ...$overrides,
        ];
    }

    private function stagePrebuiltInstall(string $dataDir): void
    {
        $pluginRoot = $this->pluginRoot();
        $composerJson = [
            'name' => 'local/task-workflow-claude-plugin',
            'type' => 'project',
            'require' => [
                'ineersa/hatfield-ext-task-workflow' => '*@dev',
                'ineersa/hatfield-extension-api' => 'dev-main',
                'mcp/sdk' => '^0.10',
                'symfony/process' => '^7.3|^8.0',
            ],
            'repositories' => [['type' => 'path', 'url' => $pluginRoot, 'options' => ['symlink' => true]]],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
        ];
        $composerJsonText = json_encode($composerJson, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n";
        $hash = hash('sha256', $composerJsonText.(string) file_get_contents($pluginRoot.'/composer.json'));
        $installDir = $dataDir.'/install/'.$hash;
        mkdir($installDir.'/vendor', 0700, true);
        $projectAutoload = \dirname($pluginRoot).'/vendor/autoload.php';
        if (!is_file($projectAutoload)) {
            $projectAutoload = \dirname($pluginRoot, 3).'/vendor/autoload.php';
        }
        $this->assertFileExists($projectAutoload);
        file_put_contents($installDir.'/vendor/autoload.php', '<?php require_once '.var_export($projectAutoload, true).";\n");
        file_put_contents($installDir.'/install.complete', '');
    }

    /**
     * @param array<string, string|false> $env
     * @param list<string>                $args
     *
     * @return array<int, array<string, mixed>>
     */
    private function runLauncher(string $cwd, array $env, array $args = []): array
    {
        $messages = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
        ];
        $stdin = implode("\n", array_map(static fn (array $message): string => json_encode($message, \JSON_THROW_ON_ERROR), $messages))."\n";
        $process = new Process([\PHP_BINARY, $this->launcherPath(), ...$args], $cwd, $env, $stdin, 10.0);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $responses = [];
        foreach (explode("\n", trim($process->getOutput())) as $line) {
            $message = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            if (isset($message['id'])) {
                $responses[$message['id']] = $message;
            }
        }

        return $responses;
    }
}
