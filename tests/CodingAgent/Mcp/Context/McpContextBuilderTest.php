<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Context;

use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Preparation\SubagentChildLaunchInputFactory;
use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Context\McpContextBuilder;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tests\TestCase\PerMethodIsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;

final class McpContextBuilderTest extends PerMethodIsolatedKernelTestCase
{
    protected const bool BOOT_KERNEL_IN_SETUP = false;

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

    public function testConfigAloneProvidesGlobalAliasesBeforeAnyCatalogExists(): void
    {
        $builder = $this->builder([
            'global' => ['description' => 'Search public documentation'],
            'blank' => ['description' => '  '],
            'specialist' => ['availability' => 'specific', 'description' => 'Private telemetry'],
            'direct' => ['discovery' => 'direct'],
        ]);
        $context = $builder->build();
        $this->assertStringContainsString('global: Search public documentation', $context);
        $this->assertStringContainsString('blank: use describeServer()', $context);
        $this->assertStringNotContainsString('specialist', $context);
        $this->assertStringNotContainsString('Private telemetry', $context);
        // Code mode reaches every server through mcp_tool(), whatever its discovery setting.
        $this->assertStringContainsString('direct: use describeServer()', $context);
    }

    public function testScopedToolsCannotExposeOtherServersOrGrantCodeMode(): void
    {
        $builder = $this->builder(['one' => ['availability' => 'specific', 'description' => 'One service'], 'two' => ['description' => 'Other service']]);
        $this->assertSame("<mcp_servers>\nMCP servers in your scope; code_mode scripts discover and call their permitted tools. Servers may still be connecting.\none: One service\n</mcp_servers>", $builder->build(['one_read']));
        $this->assertSame('', $builder->build([]));
        $this->assertSame('', $builder->build(['one_read'], codeModeAllowed: false));
        $this->assertSame('', $this->builder(['one' => []], enabled: false)->build());
    }

    public function testConfigNameMappingAndAmbiguousNamespacesFailClosed(): void
    {
        $builder = $this->builder(['foo' => [], 'foo_bar' => [], 'odd.alias' => []]);
        $this->assertSame('', $builder->build(['foo_bar_read']));
        $this->assertStringContainsString('odd.alias: use describeServer()', $builder->build(['odd_alias_read']));
    }

    public function testServersTheClientGaveAreListedBesideConfiguredOnesWhereverTheirToolsAreGranted(): void
    {
        $builder = $this->builder(['one' => ['description' => 'One service']]);
        $clientServers = McpContextBuilder::clientServers([
            ['name' => 'client-docs', 'command' => 'not-launched'],
            ['name' => 'given', 'description' => 'Given docs', 'url' => 'https://example.test/mcp'],
            // A configured server of the same name is the one MCP connects.
            ['name' => 'one', 'description' => 'Client one', 'command' => 'not-launched'],
            // MCP refuses a whole-number name; it is not listed.
            ['name' => '123', 'command' => 'not-launched'],
        ]);
        $this->assertSame(['client-docs' => '', 'given' => 'Given docs', 'one' => 'Client one'], $clientServers);

        $this->assertSame("<mcp_servers>\nMCP servers in your scope; code_mode scripts discover and call their permitted tools. Servers may still be connecting.\none: One service\nclient-docs: use describeServer()\ngiven: Given docs\n</mcp_servers>", $builder->build(clientServers: $clientServers));
        // A child lists the client's servers whose tools it is granted, as it does configured ones.
        $this->assertSame("<mcp_servers>\nMCP servers in your scope; code_mode scripts discover and call their permitted tools. Servers may still be connecting.\ngiven: Given docs\n</mcp_servers>", $builder->build(['given_search'], clientServers: $clientServers));
        $this->assertSame('', $builder->build(['given_search']));
    }

    public function testInvalidConfigIsLoggedWithoutBlockingLaunch(): void
    {
        $logger = new TestLogger();
        $builder = $this->builder(['bad' => ['discovery' => 'invalid']], logger: $logger);
        $this->assertSame('', $builder->build());
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertStringContainsString('discovery', $logger->records[0]['context']['error']);
    }

    public function testLaunchBuilderPlacesOnlyItsOwnMcpScopeInThePrologue(): void
    {
        // Each launch variant replaces the builder before resolving its DI graph.
        self::bootKernel(['environment' => 'test', 'debug' => false]);
        $container = self::getContainer();
        $container->set(McpContextBuilder::class, $this->builder(['one' => ['description' => 'One service'], 'two' => ['description' => 'Other service']], registry: $container->get(ToolRegistryInterface::class)));
        $identity = new ChildRunIdentityDTO('parent-context', 'child-context', 'agent_context', 'test-agent', 'Task');
        $tools = ['code_mode', 'one_read'];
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
        $this->assertSame(["<mcp_servers>\nMCP servers in your scope; code_mode scripts discover and call their permitted tools. Servers may still be connecting.\none: One service\n</mcp_servers>"], $contexts);
        $this->assertStringNotContainsString('Other service', json_encode($prepared->startRunInput->messages, \JSON_THROW_ON_ERROR));

        // A child that inherits a server the parent's client gave lists it.
        $identity = new ChildRunIdentityDTO('123', '124', 'agent_given', 'test-agent', 'Task');
        $tools = ['code_mode', 'given_search'];
        $definition = new AgentDefinitionDTO(name: 'test-agent', description: 'Test', tools: null, model: 'deepseek/deepseek-v4-flash', thinking: 'high', inheritProjectContext: false);
        $prepared = $container->get(SubagentChildLaunchInputFactory::class)->buildPrepared($identity, $definition, $tools, ['mode' => 'inherited_global', 'tools' => ['given_search']], 'deepseek/deepseek-v4-flash', mcpClientServers: ['given' => 'Given docs']);
        $contexts = [];
        foreach ($prepared->startRunInput->messages as $message) {
            if ('mcp_servers' === ($message->metadata['source'] ?? null)) {
                $contexts[] = $message->content[0]['text'];
            }
        }
        $this->assertSame(["<mcp_servers>\nMCP servers in your scope; code_mode scripts discover and call their permitted tools. Servers may still be connecting.\ngiven: Given docs\n</mcp_servers>"], $contexts);
    }

    private function builder(array $servers, bool $enabled = true, ?TestLogger $logger = null, ?ToolRegistryInterface $registry = null): McpContextBuilder
    {
        $path = $this->directory.'/.hatfield/mcp.json';
        $this->assertSame($this->directory.'/.hatfield', realpath(\dirname($path)));
        $this->assertFalse(is_link($path));
        foreach ($servers as &$server) {
            $server += ['command' => 'not-launched', 'discovery' => 'codemode'];
        }
        unset($server);
        file_put_contents($path, json_encode(['mcpServers' => $servers], \JSON_THROW_ON_ERROR));
        $loader = TestMcpConfigLoaderFactory::create(new SettingsPathResolver($this->directory, $this->directory), $this->directory);

        $filters = new ToolFilterRuntimeConfig(new CodeModeConfig($enabled));
        if (null === $registry) {
            $registry = new ToolRegistry();
            $registry->registerTool(CodeModeTool::NAME, 'Code mode', static fn () => null, 'Code mode');
        }
        $filters->applyToRegistry($registry);

        return new McpContextBuilder($loader, new CodeModeConfig($enabled), $logger ?? new TestLogger(), $filters, $registry);
    }
}
