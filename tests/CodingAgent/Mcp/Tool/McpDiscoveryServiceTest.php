<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogBuilder;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpConfigDTO;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Exception\McpDiscoveryNotAvailableException;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryService;
use Ineersa\CodingAgent\Mcp\Tool\McpToolRegistrar;
use Ineersa\CodingAgent\Tests\TestCase\IsolatedKernelTestCase;

final class McpDiscoveryServiceTest extends IsolatedKernelTestCase
{
    public function testRankingAndScopedMetadata(): void
    {
        $tools = [
            new McpToolDefinitionDTO('pick_prefix', 'a', 'other', 'pick', []),
            new McpToolDefinitionDTO('desc', 'a', 'different', 'Pick.', []),
            new McpToolDefinitionDTO('second_exact', 'a', 'pick_file', '', []),
            new McpToolDefinitionDTO('substring', 'a', 'picker', 'pick', []),
            new McpToolDefinitionDTO('first_exact', 'a', 'file_pick', '', []),
            new McpToolDefinitionDTO('non_boundary', 'a', 'word', 'picker', []),
            new McpToolDefinitionDTO('forbidden', 'a', 'pick', 'Private metadata', []),
        ];
        for ($i = 0; $i < 8; ++$i) {
            $tools[] = new McpToolDefinitionDTO('extra_'.$i, 'a', 'extra_'.$i, 'pick', []);
        }
        $direct = new McpToolDefinitionDTO('direct', 'b', 'pick_file', 'Duplicated original name', []);
        $container = self::getContainer();
        $store = $container->get(McpToolCatalogStoreInterface::class);
        $catalog = new McpToolCatalogDTO(runId: 'scope', servers: [
            'a' => new McpServerCatalogEntryDTO('a', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: $tools, description: 'Unscoped private metadata'),
            'b' => new McpServerCatalogEntryDTO('b', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$direct]),
        ]);
        $store->write('scope', $catalog);
        $registrar = $container->get(McpToolRegistrar::class);
        $registrar->registerUsingCatalogFrom('scope', 'scope');
        $names = array_diff(array_column($tools, 'hatfieldName'), ['forbidden']);
        $names = ['code_mode', 'direct', 'bash', ...$names];
        $active = new ActiveToolSet($names, $names, ['second_exact' => 'parallel'], ['second_exact' => 30]);
        $service = $container->get(McpDiscoveryService::class);
        $description = $service->describeServer($active, 'scope', 'a')->description;
        $this->assertStringContainsString('Server a provides tools like: pick_prefix, desc, second_exact', $description);
        $this->assertStringNotContainsString('private', $description);
        $this->assertStringNotContainsString('extra_7', $description);
        $search = $service->searchTools($active, 'scope', "  PiCK\t ", 'a');
        $this->assertFalse($search->truncated);
        $this->assertSame(['second_exact', 'first_exact', 'substring', 'desc', ...array_map(static fn (int $i): string => 'extra_'.$i, range(0, 7)), 'pick_prefix'], array_column($search->matches, 'name'));
        $first = $service->searchTools($active, 'scope', 'PICK_FILE');
        $this->assertSame(['second_exact'], array_column($first->matches, 'name'));
        $filtered = $service->searchTools($active, 'scope', 'pick_file', 'b', 100);
        $this->assertSame(['direct'], array_column($filtered->matches, 'name'));
        $unfiltered = $service->searchTools($active, 'scope', 'duplicated', ' ');
        $this->assertSame(['direct'], array_column($unfiltered->matches, 'name'), 'A blank server selector searches every permitted server.');
        $this->assertSame([], $service->searchTools($active, 'scope', 'duplicated', 'a')->matches);
        $limited = $service->searchTools($active, 'scope', "pick\tfile", limit: 1);
        $this->assertTrue($limited->truncated);
        $this->assertSame(['second_exact'], array_column($limited->matches, 'name'));
        $server = $service->describeServer($active, 'scope', 'a', 1);
        $this->assertSame(\count($tools) - 1, $server->toolCount);
        $this->assertTrue($server->truncated);
        foreach (['forbidden', 'missing', 'bash'] as $name) {
            try {
                $service->describeTool($active, 'scope', $name);
                $this->fail('Only authorized MCP tools can be described.');
            } catch (McpDiscoveryNotAvailableException $e) {
                $this->assertSame('MCP tool not available.', $e->getMessage());
            }
        }
        // A refresh must replace metadata even when registration identities match.
        $store->write('scope', new McpToolCatalogDTO(runId: 'scope', servers: [
            'a' => new McpServerCatalogEntryDTO('a', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tools[0]], description: 'Refreshed protocol description'),
        ]));
        $registrar->registerUsingCatalogFrom('scope', 'scope');
        $this->assertStringContainsString('Refreshed protocol description', $service->describeServer($active, 'scope', 'a')->description);
        $registrar->registerUsingCatalogFrom('child', 'scope');
        $this->assertSame([], $service->availableServers($active, 'scope'));
        $store->write('scope', new McpToolCatalogDTO(runId: 'scope'));
        $registrar->registerUsingCatalogFrom('child', 'scope');
        $this->assertSame([], $service->availableServers($active, 'child'));
        $this->assertSame([], $service->availableServers($active, 'other-run'));
    }

    public function testConfiguredDescriptionRequiresFullRunScope(): void
    {
        $container = self::getContainer();
        $config = new McpConfigDTO(['fixture' => new McpServerDefinitionDTO(name: 'fixture', description: 'Configured summary')]);
        $catalog = $container->get(McpToolCatalogBuilder::class)->build($config, 'scope', 'hash', ['fixture' => [
            'status' => 'connected', 'transport' => 'stdio', 'description' => 'Protocol summary',
            'tools' => [['name' => 'public', 'inputSchema' => []], ['name' => 'private', 'inputSchema' => []]],
        ]]);
        $container->get(McpToolCatalogStoreInterface::class)->write('scope', $catalog);
        $container->get(McpToolRegistrar::class)->registerUsingCatalogFrom('scope', 'scope');
        $service = $container->get(McpDiscoveryService::class);
        $full = ['code_mode', 'fixture_public', 'fixture_private'];
        $partial = ['code_mode', 'fixture_public'];
        $fullContext = $service->describeServer(new ActiveToolSet($full, $full), 'scope', 'fixture')->description;
        $this->assertStringContainsString('Configured summary', $fullContext);
        $partialContext = $service->describeServer(new ActiveToolSet($partial, $partial), 'scope', 'fixture')->description;
        $this->assertStringContainsString('Server fixture provides tools like: fixture_public', $partialContext);
        $this->assertStringNotContainsString('summary', $partialContext);
        $this->assertStringNotContainsString('fixture_private', $partialContext);
    }

    public function testCatalogExclusionsSuppressBroadDescriptionEvenWithFullRunScope(): void
    {
        $container = self::getContainer();
        $config = new McpConfigDTO(['fixture' => new McpServerDefinitionDTO(name: 'fixture', excludeTools: ['secret'])]);
        $catalog = $container->get(McpToolCatalogBuilder::class)->build($config, 'filtered', 'hash', ['fixture' => [
            'status' => 'connected', 'transport' => 'stdio', 'description' => 'Provides secret capability',
            'tools' => [['name' => 'public', 'inputSchema' => []], ['name' => 'secret', 'inputSchema' => []]],
        ]]);
        $container->get(McpToolCatalogStoreInterface::class)->write('filtered', $catalog);
        $container->get(McpToolRegistrar::class)->registerUsingCatalogFrom('filtered', 'filtered');
        $active = new ActiveToolSet(['code_mode', 'fixture_public'], ['code_mode', 'fixture_public']);
        $service = $container->get(McpDiscoveryService::class);
        $this->assertStringContainsString('Server fixture provides tools like: fixture_public', $service->describeServer($active, 'filtered', 'fixture')->description);
        $this->assertStringNotContainsString('secret', $service->describeServer($active, 'filtered', 'fixture')->description);
        $description = $service->describeServer($active, 'filtered', 'fixture');
        $this->assertStringNotContainsString('secret', json_encode($description, \JSON_THROW_ON_ERROR));
    }

    /** Every server in scope has a state, a failed one with its own error, and one without a catalog entry is still connecting. */
    public function testServerStatesListEveryServerInScopeWithItsState(): void
    {
        $container = self::getContainer();
        $tool = new McpToolDefinitionDTO('up_read', 'up', 'read', 'Read.', []);
        $container->get(McpToolCatalogStoreInterface::class)->write('states', new McpToolCatalogDTO(runId: 'states', servers: [
            'up' => new McpServerCatalogEntryDTO('up', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool], description: 'Up service'),
            'down' => new McpServerCatalogEntryDTO('down', 'stdio', McpServerCatalogStatusEnum::FAILED, errorMessage: 'spawn down: No such file'),
            'empty' => new McpServerCatalogEntryDTO('empty', 'stdio', McpServerCatalogStatusEnum::CONNECTED),
        ]));
        $container->get(McpToolRegistrar::class)->registerUsingCatalogFrom('states', 'states');
        $active = new ActiveToolSet(['bash'], ['bash', 'up_read']);

        $this->assertSame([
            ['server' => 'up', 'state' => 'connected', 'tools' => 1, 'description' => 'Up service'],
            ['server' => 'down', 'state' => 'failed', 'tools' => 0, 'description' => 'Down service', 'error' => 'spawn down: No such file'],
            ['server' => 'empty', 'state' => 'connected', 'tools' => 0, 'description' => ''],
            ['server' => 'slow', 'state' => 'connecting', 'tools' => 0, 'description' => 'Slow service'],
        ], $container->get(McpDiscoveryService::class)->serverStates($active, 'states', ['up' => 'Configured up', 'down' => 'Down service', 'empty' => '', 'slow' => 'Slow service']));
    }
}
