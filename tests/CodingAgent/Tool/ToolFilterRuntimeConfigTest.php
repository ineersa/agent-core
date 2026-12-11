<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolFilterRuntimeConfigTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, string, list<string>}>
     */
    public static function startupFilters(): iterable
    {
        yield 'inherited allowlist, empty CLI filters' => ['read', '', ['read', 'bash']];
        yield 'inherited allowlist, CLI allowlist' => ['read', 'bash', ['bash']];
        yield 'no inherited allowlist, empty CLI filters' => [null, '', ['read', 'bash']];
    }

    /**
     * @param list<string> $expectedTools
     */
    #[DataProvider('startupFilters')]
    public function testTheRegistryFollowsTheCurrentCommandsAllowlistAfterStartup(?string $inherited, string $cliTools, array $expectedTools): void
    {
        $registry = new ToolRegistry();
        foreach (['read', 'bash'] as $name) {
            $registry->registerTool(name: $name, description: $name, handler: new class {}, promptLine: $name);
        }
        // Code mode enabled: no tool is excluded by settings, so the registry needs no code_mode tool.
        $filter = new ToolFilterRuntimeConfig(new CodeModeConfig(enabled: true));

        // Extension loading applies the allowlist inherited from an enclosing Hatfield,
        // as hydrateFromEnvironment() stores it. Set directly so the HATFIELD_TOOLS*
        // values of a session running this test cannot leak in.
        $filter->tools = $inherited ?? '';
        $filter->applyToRegistry($registry);

        // Startup then applies the current command's filters, which are authoritative.
        $filter->applyFromCli($cliTools, '', $registry);

        $this->assertSame($cliTools, $filter->tools);
        $this->assertSame($expectedTools, $registry->activeToolNames());
        $this->assertSame($cliTools, $filter->processEnv()['HATFIELD_TOOLS']);
    }

    /**
     * A launch on the direct surface (ACP) keeps code mode out of every process, whatever the settings say, and
     * its consumers, a consumer that replaces one, and the child runs they execute read the surface back from the
     * environment the launch gives them.
     */
    public function testTheDirectSurfaceKeepsCodeModeOutAndReachesEveryWorker(): void
    {
        $launch = new ToolFilterRuntimeConfig(new CodeModeConfig(enabled: true));
        $launch->surface = ToolSurfaceModeEnum::Direct;
        $this->assertSame(['--tools-excluded=code_mode'], $launch->controllerArgs());
        $env = $launch->processEnv();
        $this->assertSame(['HATFIELD_TOOLS' => '', 'HATFIELD_TOOLS_EXCLUDED' => 'code_mode', 'HATFIELD_TOOL_SURFACE' => 'direct'], $env);

        $previous = [];
        foreach ($env as $name => $value) {
            $previous[$name] = $_SERVER[$name] ?? null;
            $_SERVER[$name] = $value;
        }
        try {
            $worker = new ToolFilterRuntimeConfig(new CodeModeConfig(enabled: true));
            $worker->hydrateFromEnvironment();
        } finally {
            foreach ($previous as $name => $value) {
                if (null === $value) {
                    unset($_SERVER[$name]);
                } else {
                    $_SERVER[$name] = $value;
                }
            }
        }

        $registry = new ToolRegistry();
        foreach (['code_mode', 'edit', 'bash'] as $name) {
            $registry->registerTool(name: $name, description: $name, handler: new class {}, promptLine: $name);
        }
        $worker->applyToRegistry($registry);
        $this->assertSame(ToolSurfaceModeEnum::Direct, $worker->surface);
        $this->assertSame(['edit', 'bash'], $registry->activeToolNames());
    }
}
