<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Context;

use Ineersa\AgentCore\Domain\Message\AgentMessage;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Agent\Artifact\AgentArtifactKindEnum;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Agent\Execution\ChildRun\Contract\ChildRunIdentityDTO;
use Ineersa\CodingAgent\Agent\Execution\Subagent\ChildRun\Preparation\SubagentChildLaunchInputFactory;
use Ineersa\CodingAgent\Agent\Fork\ForkChildLaunchInputBuilder;
use Ineersa\CodingAgent\Agent\Fork\ForkLaunchTaskDTO;
use Ineersa\CodingAgent\Agent\Tool\ForkToolHandler;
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
use PHPUnit\Framework\Attributes\DataProvider;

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
        $this->assertStringNotContainsString('direct:', $context);
    }

    public function testScopedToolsCannotExposeOtherServersOrGrantCodeMode(): void
    {
        $builder = $this->builder(['one' => ['availability' => 'specific', 'description' => 'One service'], 'two' => ['description' => 'Other service']]);
        $this->assertSame("<mcp_servers>\none: One service\n</mcp_servers>", $builder->build(['one_read']));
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

    public function testInvalidConfigIsLoggedWithoutBlockingLaunch(): void
    {
        $logger = new TestLogger();
        $builder = $this->builder(['bad' => ['discovery' => 'invalid']], logger: $logger);
        $this->assertSame('', $builder->build());
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertStringContainsString('discovery', $logger->records[0]['context']['error']);
    }

    #[DataProvider('childKinds')]
    public function testLaunchBuildersPlaceOnlyTheirOwnMcpScopeInThePrologue(AgentArtifactKindEnum $kind): void
    {
        // Each launch variant replaces the builder before resolving its DI graph.
        self::bootKernel(['environment' => 'test', 'debug' => false]);
        $container = self::getContainer();
        $container->set(McpContextBuilder::class, $this->builder(['one' => ['description' => 'One service'], 'two' => ['description' => 'Other service']], registry: $container->get(ToolRegistryInterface::class)));
        $identity = new ChildRunIdentityDTO('parent-context', 'child-context', 'agent_context', 'test-agent', 'Task', $kind);
        $tools = ['code_mode', 'one_read'];
        $mcp = ['mode' => 'specific', 'tools' => ['one_read']];
        if (AgentArtifactKindEnum::Fork === $kind) {
            $inherited = [new AgentMessage('user-context', [['type' => 'text', 'text' => 'Other service']], metadata: ['source' => 'mcp_servers']), new AgentMessage('user', [['type' => 'text', 'text' => 'Earlier question']])];
            $prepared = $container->get(ForkChildLaunchInputBuilder::class)->buildPrepared($identity, new ForkLaunchTaskDTO('Task', $inherited, modelOverride: 'deepseek/deepseek-v4-flash', reasoningOverride: 'high'), ['tools' => $tools, 'mcp' => $mcp], 'deepseek/deepseek-v4-flash');
        } else {
            $definition = new AgentDefinitionDTO(name: 'test-agent', description: 'Test', tools: $tools, model: 'deepseek/deepseek-v4-flash', thinking: 'high', inheritProjectContext: false);
            $prepared = $container->get(SubagentChildLaunchInputFactory::class)->buildPrepared($identity, $definition, $tools, $mcp, 'deepseek/deepseek-v4-flash');
        }
        $contexts = [];
        foreach ($prepared->startRunInput->messages as $message) {
            if ('user' === $message->role) {
                break;
            }
            if ('mcp_servers' === ($message->metadata['source'] ?? null)) {
                $contexts[] = $message->content[0]['text'];
            }
        }
        $this->assertSame(["<mcp_servers>\none: One service\n</mcp_servers>"], $contexts);
        $this->assertStringNotContainsString('Other service', json_encode($prepared->startRunInput->messages, \JSON_THROW_ON_ERROR));
    }

    public static function childKinds(): iterable
    {
        yield 'subagent' => [AgentArtifactKindEnum::Subagent];
        yield 'fork' => [AgentArtifactKindEnum::Fork];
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
            // The runtime filter always excludes fork, even in this minimal registry.
            $registry->registerTool(ForkToolHandler::NAME, 'Fork', static fn () => null, 'Fork');
        }
        $filters->applyToRegistry($registry);

        return new McpContextBuilder($loader, new CodeModeConfig($enabled), $logger ?? new TestLogger(), $filters, $registry);
    }
}
