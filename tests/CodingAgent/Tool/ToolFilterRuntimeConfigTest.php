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
        foreach (['read', 'bash'] as $name) {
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
     * A launch's surface, `direct` for ACP, reaches its controller, its consumers, a consumer that replaces one,
     * and the child runs they execute through the environment the launch gives them, over the setting's.
     */
    public function testALaunchsSurfaceReachesEveryProcess(): void
    {
        $launch = new ToolFilterRuntimeConfig();
        $this->assertSame([], $launch->controllerArgs());
        $launch->surface = ToolSurfaceModeEnum::Direct;
        $env = $launch->processEnv();
        $this->assertSame(['HATFIELD_TOOLS' => '', 'HATFIELD_TOOLS_EXCLUDED' => '', 'HATFIELD_TOOL_SURFACE' => 'direct'], $env);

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
        foreach (['edit', 'bash'] as $name) {
            $registry->registerTool(name: $name, description: $name, handler: new class {}, promptLine: $name);
        }
        $worker->applyToRegistry($registry);
        $this->assertSame(ToolSurfaceModeEnum::Direct, $worker->surface);
        $this->assertSame(['edit', 'bash'], $registry->activeToolNames());
    }

    /**
     * `--tools=none` reaches the controller of a session and a consumer the way an allowlist does, and means no
     * tool in either: an allowlist no tool is in, not an omitted one. An empty filter still means every tool, and
     * still reaches them as no option and no value.
     */
    public function testNoneReachesEveryProcessAndMeansNoToolThere(): void
    {
        $launch = new ToolFilterRuntimeConfig();
        $launchRegistry = new ToolRegistry();
        $this->registerTools($launchRegistry, 'read', 'bash');

        $launch->applyFromCli('none', 'bash', $launchRegistry);

        $this->assertSame('none', $launch->tools);
        $this->assertSame([], $launchRegistry->activeToolNames());
        // What the controller of every session is started with.
        $this->assertSame(['--tools=none', '--tools-excluded=bash'], $launch->controllerArgs());
        $env = $launch->processEnv();
        $this->assertSame('none', $env['HATFIELD_TOOLS']);

        $previous = $_SERVER['HATFIELD_TOOLS'] ?? null;
        $_SERVER['HATFIELD_TOOLS'] = $env['HATFIELD_TOOLS'];
        try {
            // A consumer gets the filters only through the environment.
            $worker = new ToolFilterRuntimeConfig();
            $worker->hydrateFromEnvironment();
        } finally {
            if (null === $previous) {
                unset($_SERVER['HATFIELD_TOOLS']);
            } else {
                $_SERVER['HATFIELD_TOOLS'] = $previous;
            }
        }
        $workerRegistry = new ToolRegistry();
        $this->registerTools($workerRegistry, 'edit', 'bash');
        $worker->applyToRegistry($workerRegistry);
        $this->assertSame('none', $worker->tools);
        $this->assertSame([], $workerRegistry->activeToolNames());
        $this->assertSame(['--tools=none'], $worker->controllerArgs());
        $this->assertSame('none', $worker->processEnv()['HATFIELD_TOOLS']);

        // An empty filter still means every tool, and reaches no process as an option or a value.
        $launch->applyFromCli('', '', $launchRegistry);
        $this->assertSame([], $launch->controllerArgs());
        $this->assertSame(['HATFIELD_TOOLS' => '', 'HATFIELD_TOOLS_EXCLUDED' => '', 'HATFIELD_TOOL_SURFACE' => 'cli'], $launch->processEnv());
        $this->assertSame(['read', 'bash'], $launchRegistry->activeToolNames());
    }

    private function registerTools(ToolRegistry $registry, string ...$names): void
    {
        foreach ($names as $name) {
            $registry->registerTool(name: $name, description: $name, handler: new class {}, promptLine: $name);
        }
    }
}
