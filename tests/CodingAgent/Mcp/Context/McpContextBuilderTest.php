<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Context;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Preparation\SubagentChildLaunchInputFactory;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;

final class McpContextBuilderTest extends PerMethodIsolatedKernelTestCase
{
    protected const bool BOOT_KERNEL_IN_SETUP = false;

    private const string HEADER = "<mcp_servers>\nMCP servers in your scope; find their tools with `hatfield mcp search <query>` or `hatfield mcp describe <server>` in bash, and call one with `hatfield mcp <tool> --<arg> <value> …`. Servers may still be connecting.\n";

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = TestDirectoryIsolation::createProjectTempDir('mcp-context');
        TestDirectoryIsolation::createHatfieldTree($this->directory);
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->directory);
        parent::tearDown();
    }

    /** `hatfield mcp` reaches every server from bash, so the cli surface lists every server for all, from the config alone. */
    public function testConfigAloneProvidesGlobalAliasesBeforeAnyCatalogExists(): void
    {
        $this->assertSame(
            self::HEADER."global: Search public documentation\nblank: run hatfield mcp describe blank\nplain: Plain service\n</mcp_servers>",
            $this->builder([
                'global' => ['description' => 'Search public documentation'],
                'blank' => ['description' => '  '],
                'specialist' => ['availability' => 'specific', 'description' => 'Private telemetry'],
                'plain' => ['description' => 'Plain service'],
            ])->build(),
        );
    }

    /** A child's own grant decides, and only with bash among its tools; ACP's direct surface has no CLI. */
    public function testScopedToolsCannotExposeOtherServersAndNeedTheCli(): void
    {
        $builder = $this->builder(['one' => ['availability' => 'specific', 'description' => 'One service'], 'two' => ['description' => 'Other service']]);
        $this->assertSame(self::HEADER."one: One service\n</mcp_servers>", $builder->build(['one_read']));
        $this->assertSame('', $builder->build([]));
        $this->assertSame('', $builder->build(['one_read'], bashAllowed: false));
        $this->assertSame('', $this->builder(['one' => []], surface: ToolSurfaceModeEnum::Direct)->build());
        // The parent needs bash in its own tool set.
        $this->assertSame('', $this->builder(['one' => []], registry: new ToolRegistry())->build());
    }

    public function testConfigNameMappingAndAmbiguousNamespacesFailClosed(): void
    {
        $builder = $this->builder(['foo' => [], 'foo_bar' => [], 'odd.alias' => []]);
        $this->assertSame('', $builder->build(['foo_bar_read']));
        $this->assertStringContainsString('odd.alias: run hatfield mcp describe odd.alias', $builder->build(['odd_alias_read']));
    }

    public function testInvalidConfigIsLoggedWithoutBlockingLaunch(): void
    {
        $logger = new TestLogger();
        $builder = $this->builder(['bad' => ['availability' => 'sometimes']], logger: $logger);
        $this->assertSame('', $builder->build());
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertStringContainsString('availability', $logger->records[0]['context']['error']);
    }

    public function testLaunchBuilderPlacesOnlyItsOwnMcpScopeInThePrologue(): void
    {
        // Each launch variant replaces the builder before resolving its DI graph.
        self::bootKernel(['environment' => 'test', 'debug' => false]);
        $container = self::getContainer();
        $container->set(McpContextBuilder::class, $this->builder(['one' => ['description' => 'One service'], 'two' => ['description' => 'Other service']], registry: $container->get(ToolRegistryInterface::class)));
        $identity = new ChildRunIdentityDTO('parent-context', 'child-context', 'agent_context', 'test-agent', 'Task');
        $tools = ['bash', 'one_read'];
        $mcp = ['mode' => 'specific', 'tools' => ['one_read']];
        $definition = new AgentDefinitionDTO(name: 'test-agent', description: 'Test', tools: $tools, model: 'deepseek/deepseek-v4-flash', thinking: 'high', inheritProjectContext: false);
        $prepared = $container->get(SubagentChildLaunchInputFactory::class)->buildPrepared($identity, $definition, $tools, $mcp, 'deepseek/deepseek-v4-flash');
        $contexts = [];
        foreach ($prepared->startRunInput->messages as $message) {
            if ('user' === $message->role) {
                break;
            }
            if ('mcp_servers' === ($message->metadata['source'] ?? null)) {
                $contexts[] = $message->content[0]['text'];
            }
        }
        $this->assertSame([self::HEADER."one: One service\n</mcp_servers>"], $contexts);
        $this->assertStringNotContainsString('Other service', json_encode($prepared->startRunInput->messages, \JSON_THROW_ON_ERROR));
    }

    private function builder(array $servers, ?TestLogger $logger = null, ?ToolRegistryInterface $registry = null, ToolSurfaceModeEnum $surface = ToolSurfaceModeEnum::Cli): McpContextBuilder
    {
        $path = $this->directory.'/.hatfield/mcp.json';
        $this->assertSame($this->directory.'/.hatfield', realpath(\dirname($path)));
        $this->assertFalse(is_link($path));
        foreach ($servers as &$server) {
            $server += ['command' => 'not-launched'];
        }
        unset($server);
        file_put_contents($path, json_encode(['mcpServers' => $servers], \JSON_THROW_ON_ERROR));
        $loader = TestMcpConfigLoaderFactory::create(new SettingsPathResolver($this->directory, $this->directory), $this->directory);

        $filters = new ToolFilterRuntimeConfig();
        $filters->surface = $surface;
        if (null === $registry) {
            $registry = new ToolRegistry();
            $registry->registerTool(BashTool::NAME, 'Bash', static fn () => null, 'Bash');
        }

        return new McpContextBuilder($loader, $logger ?? new TestLogger(), $filters, $registry);
    }
}
