<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Tool;

use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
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
            $registry->registerTool(name: $name, description: $name, handler: new \stdClass(), promptLine: $name);
        }
        // Code mode enabled: no tool is excluded by settings, so the registry needs no code_mode tool.
        $filter = new ToolFilterRuntimeConfig(new CodeModeConfig(enabled: true));

        // Extension loading applies the allowlist inherited from an enclosing Hatfield.
        $previous = getenv('HATFIELD_TOOLS');
        putenv(null === $inherited ? 'HATFIELD_TOOLS' : 'HATFIELD_TOOLS='.$inherited);
        try {
            $filter->hydrateFromEnvironment();
            $filter->applyToRegistry($registry);
        } finally {
            putenv(false === $previous ? 'HATFIELD_TOOLS' : 'HATFIELD_TOOLS='.$previous);
        }

        // Startup then applies the current command's filters, which are authoritative.
        $filter->applyFromCli($cliTools, '', $registry);

        $this->assertSame($cliTools, $filter->tools);
        $this->assertSame($expectedTools, $registry->activeToolNames());
        $this->assertSame($cliTools, $filter->processEnv()['HATFIELD_TOOLS']);
    }
}
