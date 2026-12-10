<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Domain\Run\RunState;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Schema\EventPayloadNormalizer;
use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Extension\ChildRunExtensionAllowlistReaderInterface;
use Ineersa\CodingAgent\Extension\ExtensionToolHandlerAdapter;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpServerDiscoveryEnum;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryToolSetResolver;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandlerFactory;
use Ineersa\CodingAgent\Mcp\Tool\McpToolInvoker;
use Ineersa\CodingAgent\Repository\RunOperationalProjectionRepository;
use Ineersa\CodingAgent\Session\Contract\RunHistorySourceProviderInterface;
use Ineersa\CodingAgent\Session\HatfieldSessionStore;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\Hatfield\ExtensionApi\Tool\ExtensionToolHandlerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Extends {@see IsolatedKernelTestCase} for the production resolver chain, whose project configures an MCP
 * server of each discovery setting and a `specific` one.
 */
final class McpDiscoveryToolSetResolverTest extends IsolatedKernelTestCase
{
    private const array ALL = ['read', 'edit', 'code_mode', 'ask_human', 'schedule', 'session_store', 'fixture_echo', 'fixture_extension', 'subagent', 'memory_search', 'catalog_search'];

    public function testCodeModeShowsOnlyDirectToolsAndAllowsOnlyToolsWithARole(): void
    {
        $active = new ActiveToolSet(self::ALL, self::ALL, ['read' => 'parallel'], ['fixture_echo' => 5]);
        $switched = new McpDiscoveryToolSetResolver($this->inner($active), $this->registry())->resolve('toolset:run:7:turn:3', 3, '7');

        // A `direct` server's MCP tool stays a provider tool; a `codemode` server's does not.
        $this->assertSame(['code_mode', 'ask_human', 'schedule', 'fixture_echo', 'subagent'], $switched->toolNames);
        // Direct tools, tools with a function and MCP tools stay executable, and extension
        // tools for their extensions; edit, a built-in with no role in code mode, does not.
        $this->assertSame(['read', 'code_mode', 'ask_human', 'schedule', 'session_store', 'fixture_echo', 'fixture_extension', 'subagent', 'memory_search', 'catalog_search'], $switched->allowListNames);
        $this->assertSame($active->executionModes, $switched->executionModes);
        $this->assertSame($active->timeoutSeconds, $switched->timeoutSeconds);
    }

    /** An extension's own invocation resolves 'registered': it keeps every tool of the run, edit included. */
    public function testAnExtensionInvocationKeepsEveryToolWhileCodeModeIsOn(): void
    {
        $active = new ActiveToolSet(self::ALL, self::ALL);
        $registered = new McpDiscoveryToolSetResolver($this->inner($active), $this->registry())->resolve('registered', 3, '7');

        $this->assertSame(self::ALL, $registered->allowListNames);
        $this->assertSame(['code_mode', 'ask_human', 'schedule', 'fixture_echo', 'subagent'], $registered->toolNames, 'The surface still switches.');
    }

    public function testWithoutCodeModeTheSurfaceAndAllowlistAreUnchanged(): void
    {
        // Every MCP tool is a provider tool then, whatever its server's discovery setting.
        $withoutCodeMode = new ActiveToolSet(['read', 'edit', 'fixture_extension', 'fixture_echo', 'catalog_search'], ['read', 'edit', 'fixture_extension', 'fixture_echo', 'catalog_search']);
        $this->assertSame($withoutCodeMode, new McpDiscoveryToolSetResolver($this->inner($withoutCodeMode), $this->registry())->resolve('registered'));

        // A child scope that denies code_mode keeps its normal surface too.
        $denied = new ActiveToolSet(['read', 'edit', 'code_mode'], ['read', 'edit']);
        $this->assertSame($denied, new McpDiscoveryToolSetResolver($this->inner($denied), $this->registry())->resolve('registered'));
    }

    /**
     * Through the whole production chain, with numeric run ids: each request's tool set holds the direct-server
     * MCP tools its run may use, a child's its granted ones, and no `codemode` server's.
     */
    public function testTheProductionChainOffersEachRunItsDirectMcpToolsAndAChildItsGrantedOnes(): void
    {
        $container = self::getContainer();
        $registry = $container->get(ToolRegistryInterface::class);
        (new ToolFilterRuntimeConfig(new CodeModeConfig(true)))->applyToRegistry($registry);
        try {
            $sessions = $container->get(HatfieldSessionStore::class);
            $parent = $sessions->createSession('direct mcp parent');
            $child = $sessions->createSession('direct mcp child');
            $this->assertIsNumeric($child);
            $tool = static fn (string $server, string $name): McpToolDefinitionDTO => new McpToolDefinitionDTO($server.'_'.$name, $server, $name, 'Fixture', ['type' => 'object']);
            $container->get(McpToolCatalogStoreInterface::class)->write($parent, new McpToolCatalogDTO(runId: $parent, servers: [
                'docs' => new McpServerCatalogEntryDTO('docs', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('docs', 'search')]),
                'catalog' => new McpServerCatalogEntryDTO('catalog', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('catalog', 'lookup')], discovery: McpServerDiscoveryEnum::CodeMode),
                'private' => new McpServerCatalogEntryDTO('private', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('private', 'read')]),
            ]));
            $this->startRun($parent, null, []);
            $this->startRun($child, $parent, ['read', 'code_mode', 'docs_search', 'private_read', 'catalog_lookup']);
            $resolver = $container->get(ToolSetResolverInterface::class);

            $parentSet = $resolver->resolve('toolset:run:'.$parent.':turn:1', 1, $parent);
            $this->assertContains('docs_search', $parentSet->toolNames);
            $this->assertNotContains('catalog_lookup', $parentSet->toolNames, 'A codemode server stays behind mcp_tool().');
            $this->assertContains('catalog_lookup', $parentSet->allowListNames);
            $this->assertNotContains('private_read', $parentSet->toolNames, 'A specific server is for granted runs only.');

            $childSet = $resolver->resolve('toolset:run:'.$child.':turn:1', 1, $child);
            $this->assertContains('docs_search', $childSet->toolNames);
            $this->assertContains('private_read', $childSet->toolNames, 'The child was granted the specific server.');
            $this->assertNotContains('catalog_lookup', $childSet->toolNames);
            $this->assertNotContains('edit', $childSet->toolNames);
        } finally {
            (new ToolFilterRuntimeConfig(new CodeModeConfig(false)))->applyToRegistry($registry);
        }
    }

    protected static function configureIsolatedProjectBeforeKernelBoot(string $classCwd): void
    {
        $directory = realpath($classCwd.'/.hatfield');
        if ($directory !== $classCwd.'/.hatfield' || file_exists($directory.'/mcp.json') || is_link($directory.'/mcp.json')) {
            throw new \LogicException('Expected a disposable, empty MCP fixture destination.');
        }
        (new Filesystem())->dumpFile($directory.'/mcp.json', json_encode(['mcpServers' => [
            'docs' => ['command' => \PHP_BINARY],
            'catalog' => ['command' => \PHP_BINARY, 'discovery' => 'codemode'],
            'private' => ['command' => \PHP_BINARY, 'availability' => 'specific'],
        ]], \JSON_THROW_ON_ERROR));
    }

    /**
     * A run with its run_started record and operational projection; a child also has its parent and tool grant.
     *
     * @param list<string> $allowedTools
     */
    private function startRun(string $run, ?string $parent, array $allowedTools): void
    {
        $container = self::getContainer();
        $container->get(RunOperationalProjectionRepository::class)->replace(new RunState($run, RunStatus::Running, turnNo: 1, parentRunId: $parent));
        $metadata = ['model' => 'model', 'reasoning' => 'medium', 'session' => []];
        if (null !== $parent) {
            $metadata['session'] = ['kind' => 'agent_child', 'parent_run_id' => $parent, 'agent_name' => 'probe', 'artifact_id' => 'artifact-'.$run];
            $metadata['tools_scope'] = ['allowed_tools' => $allowedTools, 'mcp' => ['mode' => 'specific', 'tools' => ['docs_search', 'private_read', 'catalog_lookup']]];
        }
        $source = $container->get(RunHistorySourceProviderInterface::class)->historySource($run);
        (new Filesystem())->mkdir(\dirname($source->path));
        $record = $container->get(EventPayloadNormalizer::class)->normalize($run, 1, 0, 'run_started', ['payload' => ['metadata' => $metadata]]);
        file_put_contents($source->path, json_encode($record, \JSON_THROW_ON_ERROR)."\n", \FILE_APPEND);
    }

    private function registry(): ToolRegistry
    {
        $registry = new ToolRegistry();
        $handler = new \stdClass();
        foreach (['read', 'session_store', 'memory_search'] as $name) {
            $registry->registerTool($name, 'Fixture.', $handler, $name, runtimeDefinition: 'function '.$name.'() ');
        }
        foreach (['edit', 'code_mode', 'ask_human', 'schedule', 'subagent'] as $name) {
            $registry->registerTool($name, 'Fixture.', $handler, $name);
        }
        $extension = new ExtensionToolHandlerAdapter($this->createStub(ExtensionToolHandlerInterface::class), new StackToolExecutionContextAccessor(), $this->createStub(ChildRunExtensionAllowlistReaderInterface::class));
        $registry->registerTool('fixture_extension', 'Fixture.', $extension, 'fixture_extension');
        $invoker = (new \ReflectionClass(McpToolInvoker::class))->newInstanceWithoutConstructor();
        $registry->addDynamicTool('fixture_echo', 'Fixture.', (new McpToolHandlerFactory($invoker))->create('fixture', 'echo', discovery: McpServerDiscoveryEnum::Direct), ['type' => 'object']);
        $registry->addDynamicTool('catalog_search', 'Fixture.', (new McpToolHandlerFactory($invoker))->create('catalog', 'search', discovery: McpServerDiscoveryEnum::CodeMode), ['type' => 'object']);

        return $registry;
    }

    private function inner(ActiveToolSet $active): ToolSetResolverInterface
    {
        $inner = $this->createStub(ToolSetResolverInterface::class);
        $inner->method('resolve')->willReturn($active);

        return $inner;
    }
}
