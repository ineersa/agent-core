<?php

declare(strict_types=1);

namespace Ineersa\HatfieldExt\ObservationalMemory\Tests;

use Ineersa\HatfieldExt\ObservationalMemory\Tests\Support\OmTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Covers claude/bin, the plugin's MCP server and hook entry points.
 */
final class ObservationalMemoryPluginLauncherTest extends OmTestCase
{
    #[DataProvider('entryPoints')]
    public function testRefusesUnexpandedOrRelativeDataDirectoryWithoutWritingAnything(string $entryPoint): void
    {
        foreach (['${CLAUDE_PLUGIN_DATA}', 'relative/data', ''] as $dataDir) {
            $process = new Process(
                [\PHP_BINARY, $this->pluginRoot().'/claude/bin/'.$entryPoint],
                $this->directory,
                $this->isolatedEnv([
                    'CLAUDE_PLUGIN_DATA' => $dataDir,
                    'CLAUDE_PROJECT_DIR' => $this->directory,
                ]),
                '{}',
                10.0,
            );
            $process->run();

            $this->assertSame(1, $process->getExitCode(), $dataDir);
            $this->assertStringContainsString('CLAUDE_PLUGIN_DATA must be an absolute path', $process->getErrorOutput());
            // stdout is the MCP stream, or for a hook, text that could reach the conversation.
            $this->assertSame('', $process->getOutput());
            $this->assertSame([], array_values(array_diff((array) scandir($this->directory), ['.', '..'])));
        }
    }

    #[DataProvider('entryPoints')]
    public function testRefusesUnexpandedOrRelativePluginDataWithoutWritingAnything(string $entryPoint): void
    {
        foreach (['${PLUGIN_DATA}', 'relative/data', ''] as $dataDir) {
            $process = new Process(
                [\PHP_BINARY, $this->pluginRoot().'/claude/bin/'.$entryPoint],
                $this->directory,
                $this->isolatedEnv([
                    'PLUGIN_ROOT' => $this->pluginRoot(),
                    'PLUGIN_DATA' => $dataDir,
                    'PWD' => $this->directory,
                ]),
                '{}',
                10.0,
            );
            $process->run();

            $this->assertSame(1, $process->getExitCode(), $dataDir);
            $this->assertStringContainsString('PLUGIN_DATA must be an absolute path', $process->getErrorOutput());
            $this->assertSame('', $process->getOutput());
            $this->assertSame([], array_values(array_diff((array) scandir($this->directory), ['.', '..'])));
        }
    }

    public function testServesMcpOverStdioForAgyInstalledPluginUsingPwd(): void
    {
        $project = $this->directory.'/project';
        mkdir($project.'/.git', 0o750, true);
        mkdir($project.'/.hatfield', 0o750, true);
        file_put_contents($project.'/.hatfield/settings.yaml', "extensions:\n    settings:\n        observational_memory:\n            librarian: {url: 'http://librarian.test/_mcp'}\n");
        $dataDir = $this->directory.'/plugin-data';
        $this->stagePrebuiltInstall($dataDir);

        $responses = $this->runMcpLauncher(
            $this->pluginRoot(),
            $this->isolatedEnv([
                'HOME' => $this->directory,
                'PLUGIN_ROOT' => $this->pluginRoot(),
                'PLUGIN_DATA' => $dataDir,
                'PWD' => $project,
            ]),
        );

        $manifest = json_decode((string) file_get_contents($this->pluginRoot().'/plugin.json'), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame('observational-memory', $responses[1]['result']['serverInfo']['name']);
        $this->assertSame($manifest['version'], $responses[1]['result']['serverInfo']['version']);
        $this->assertSame(['memory_search', 'recall'], array_column($responses[2]['result']['tools'], 'name'));
    }

    public function testUsesAntigravityAppDataDirWhenWorkspaceLocalPluginHasNoPluginData(): void
    {
        $project = $this->directory.'/project';
        mkdir($project.'/.git', 0o750, true);
        mkdir($project.'/.hatfield', 0o750, true);
        file_put_contents($project.'/.hatfield/settings.yaml', "extensions:\n    settings:\n        observational_memory:\n            librarian: {url: 'http://librarian.test/_mcp'}\n");
        $appDataDir = $this->directory.'/app-data';
        $this->stagePrebuiltInstall($appDataDir.'/plugin-data/observational-memory');

        $responses = $this->runMcpLauncher(
            $this->pluginRoot(),
            $this->isolatedEnv([
                'HOME' => $this->directory,
                'PLUGIN_ROOT' => $this->pluginRoot(),
                'ANTIGRAVITY_APP_DATA_DIR' => $appDataDir,
                'PWD' => $project,
            ]),
        );

        $this->assertSame(['memory_search', 'recall'], array_column($responses[2]['result']['tools'], 'name'));
    }

    public function testAgyHookRunsWithPluginRootCwdAndAlwaysEmitsEmptyJsonObject(): void
    {
        $dataDir = $this->directory.'/plugin-data';
        $this->stagePrebuiltInstall($dataDir);

        // AGY launches hooks with cwd=PLUGIN_ROOT and PWD=PLUGIN_ROOT; project cwd comes from stdin JSON.
        $process = new Process(
            [\PHP_BINARY, $this->pluginRoot().'/claude/bin/observational-memory-agy-hook'],
            $this->pluginRoot(),
            $this->isolatedEnv([
                'HOME' => $this->directory,
                'PLUGIN_ROOT' => $this->pluginRoot(),
                'PLUGIN_DATA' => $dataDir,
                'PWD' => $this->pluginRoot(),
            ]),
            'not-valid-json',
            10.0,
        );
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame("{}\n", $process->getOutput());
        $this->assertStringContainsString('om.agy.observe_hook_failed', $process->getErrorOutput());
    }

    public function testInstallationWhoseHostDoesNotLoadIsNotMarkedCompleteAndInstallsAgain(): void
    {
        $dataDir = $this->directory.'/plugin-data';
        mkdir($dataDir, 0o700);
        $installed = '<?php require_once '.var_export($this->projectAutoload(), true).";\n";
        // The Extension API interface as an older mirror would ship it: it still
        // declares a method this plugin's host no longer implements.
        $mismatched = $installed
            ."spl_autoload_register(static function (string \$class): void {\n"
            ."    if ('Ineersa\\\\Hatfield\\\\ExtensionApi\\\\Exec\\\\ExecInterface' === \$class) {\n"
            ."        eval('namespace Ineersa\\\\Hatfield\\\\ExtensionApi\\\\Exec; interface ExecInterface { public function removedFromThisPlugin(): void; }');\n"
            ."    }\n"
            ."}, true, true);\n";
        $env = $this->isolatedEnv([
            'HOME' => $this->directory,
            'CLAUDE_PLUGIN_DATA' => $dataDir,
            'CLAUDE_PROJECT_DIR' => $this->directory,
            'COMPOSER_BINARY' => $this->fakeComposer($dataDir, $mismatched),
        ]);

        // Hooks and the MCP server share the installation.
        foreach (['observational-memory-mcp', 'observational-memory-hook'] as $previousRuns => $entryPoint) {
            $process = new Process([\PHP_BINARY, $this->pluginRoot().'/claude/bin/'.$entryPoint], $this->directory, $env, '', 10.0);
            $process->run();

            $this->assertSame(1, $process->getExitCode(), $process->getErrorOutput());
            $this->assertSame('', $process->getOutput());
            $this->assertStringContainsString('ExecInterface::removedFromThisPlugin', $process->getErrorOutput());
            $this->assertStringContainsString('observational-memory: the installed Extension API does not match this plugin version; the next start installs again', $process->getErrorOutput());
            $this->assertSame([], glob($dataDir.'/install/*/install.complete'));
            $this->assertCount($previousRuns + 1, (array) file($dataDir.'/composer-runs'));
        }

        // The mirror caught up: the next start repairs the same installation, and later starts reuse it.
        $this->fakeComposer($dataDir, $installed);
        foreach ([1, 2] as $start) {
            $responses = $this->runMcpLauncher($this->directory, $env);
            $this->assertSame('observational-memory', $responses[1]['result']['serverInfo']['name']);
            $this->assertCount(1, (array) glob($dataDir.'/install/*/install.complete'));
            $this->assertCount(3, (array) file($dataDir.'/composer-runs'), 'start '.$start);
        }
        $this->assertCount(1, array_unique((array) file($dataDir.'/composer-runs')));
    }

    public static function entryPoints(): iterable
    {
        yield 'mcp server' => ['observational-memory-mcp'];
        yield 'claude hook' => ['observational-memory-hook'];
        yield 'agy hook' => ['observational-memory-agy-hook'];
    }

    private function pluginRoot(): string
    {
        return \dirname(__DIR__);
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
            'name' => 'local/observational-memory-claude-plugin',
            'type' => 'project',
            'require' => [
                'ineersa/hatfield-ext-observational-memory' => '*@dev',
                'ineersa/hatfield-extension-api' => 'dev-main',
            ],
            'repositories' => [['type' => 'path', 'url' => $pluginRoot, 'options' => ['symlink' => true]]],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
        ];
        $composerJsonText = json_encode($composerJson, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n";
        $hash = hash('sha256', $composerJsonText.(string) file_get_contents($pluginRoot.'/composer.json'));
        $installDir = $dataDir.'/install/'.$hash;
        mkdir($installDir.'/vendor', 0o700, true);
        file_put_contents($installDir.'/vendor/autoload.php', '<?php require_once '.var_export($this->projectAutoload(), true).";\n");
        file_put_contents($installDir.'/install.complete', '');
    }

    private function projectAutoload(): string
    {
        $projectAutoload = \dirname($this->pluginRoot()).'/vendor/autoload.php';
        if (!is_file($projectAutoload)) {
            $projectAutoload = \dirname($this->pluginRoot(), 3).'/vendor/autoload.php';
        }
        $this->assertFileExists($projectAutoload);

        return $projectAutoload;
    }

    /**
     * Writes an executable stand-in for Composer: it records each run in
     * $dataDir/composer-runs and writes $autoload as the installation's
     * vendor/autoload.php.
     */
    private function fakeComposer(string $dataDir, string $autoload): string
    {
        $path = $dataDir.'/fake-composer';
        file_put_contents($path, '#!'.\PHP_BINARY."\n<?php\n"
            .'$dir = substr((string) current(preg_grep(\'/^--working-dir=/\', $argv)), strlen(\'--working-dir=\'));'."\n"
            .'file_put_contents('.var_export($dataDir.'/composer-runs', true).', $dir."\\n", FILE_APPEND);'."\n"
            .'is_dir($dir.\'/vendor\') || mkdir($dir.\'/vendor\', 0700, true);'."\n"
            .'file_put_contents($dir.\'/vendor/autoload.php\', '.var_export($autoload, true).');'."\n");
        chmod($path, 0o700);

        return $path;
    }

    /**
     * @param array<string, string|false> $env
     * @param list<string>                $args
     *
     * @return array<int, array<string, mixed>>
     */
    private function runMcpLauncher(string $cwd, array $env, array $args = []): array
    {
        $messages = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
        ];
        $stdin = implode("\n", array_map(static fn (array $message): string => json_encode($message, \JSON_THROW_ON_ERROR), $messages))."\n";
        $process = new Process([\PHP_BINARY, $this->pluginRoot().'/claude/bin/observational-memory-mcp', ...$args], $cwd, $env, $stdin, 10.0);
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
