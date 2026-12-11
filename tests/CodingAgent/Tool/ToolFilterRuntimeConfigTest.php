<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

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
        foreach (['read', 'bash', 'code_mode'] as $name) {
            $registry->registerTool(name: $name, description: $name, handler: new class {}, promptLine: $name);
        }
        $filter = new ToolFilterRuntimeConfig();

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
     * No surface offers code mode. A launch's surface, `direct` for ACP, reaches its controller, its consumers,
     * a consumer that replaces one, and the child runs they execute through the environment the launch gives
     * them; without it a process starts from the setting.
     */
    public function testNoSurfaceOffersCodeModeAndALaunchsSurfaceReachesEveryProcess(): void
    {
        $launch = new ToolFilterRuntimeConfig();
        $this->assertSame(['--tools-excluded=code_mode'], $launch->controllerArgs());
        $launch->surface = ToolSurfaceModeEnum::Direct;
        $env = $launch->processEnv();
        $this->assertSame(['HATFIELD_TOOLS' => '', 'HATFIELD_TOOLS_EXCLUDED' => 'code_mode', 'HATFIELD_TOOL_SURFACE' => 'direct'], $env);

        $previous = [];
        foreach ($env as $name => $value) {
            $previous[$name] = $_SERVER[$name] ?? null;
            $_SERVER[$name] = $value;
        }
        try {
            // The setting says `cli`; the launch's surface wins.
            $worker = new ToolFilterRuntimeConfig(ToolSurfaceModeEnum::Cli);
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

        $this->assertSame(ToolSurfaceModeEnum::Direct, new ToolFilterRuntimeConfig(ToolSurfaceModeEnum::Direct)->surface, 'Without a launch, the setting decides.');
    }
}
