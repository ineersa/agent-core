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
    public function testRankingAndScopedProjection(): void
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
            'a' => new McpServerCatalogEntryDTO('a', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: $tools, description: 'Unscoped private metadata', discovery: 'codemode'),
            'b' => new McpServerCatalogEntryDTO('b', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$direct]),
        ]);
        $store->write('scope', $catalog);
        $registrar = $container->get(McpToolRegistrar::class);
        $registrar->registerUsingCatalogFrom('scope', 'scope');
        $names = array_diff(array_column($tools, 'hatfieldName'), ['forbidden']);
        $names = ['code_mode', 'direct', 'bash', ...$names];
        $active = new ActiveToolSet($names, $names, ['second_exact' => 'parallel'], ['second_exact' => 30]);
        $service = $container->get(McpDiscoveryService::class);
        $projected = $service->project($active, 'scope');
        $this->assertSame(['code_mode', 'direct', 'bash'], $projected->toolNames);
        $this->assertSame($active->allowListNames, $projected->allowListNames);
        $this->assertSame($active->executionModes, $projected->executionModes);
        $this->assertSame($active->timeoutSeconds, $projected->timeoutSeconds);
        $this->assertStringContainsString('Server a provides tools like: pick_prefix, desc, second_exact', $projected->modelContext ?? '');
        $this->assertStringNotContainsString('private', $projected->modelContext ?? '');
        $this->assertStringNotContainsString('extra_7', $projected->modelContext ?? '');
        $withoutCodeMode = new ActiveToolSet($names, \array_slice($names, 1));
        $this->assertSame($withoutCodeMode, $service->project($withoutCodeMode, 'scope'));

        $search = $service->inspect($projected, 'scope', 'search_tools', ['query' => "  PiCK\t ", 'server' => 'a']);
        $this->assertFalse($search['truncated']);
        $this->assertSame(['second_exact', 'first_exact', 'substring', 'desc', ...array_map(static fn (int $i): string => 'extra_'.$i, range(0, 7)), 'pick_prefix'], array_column($search['matches'], 'name'));
        $first = $service->inspect($projected, 'scope', 'search_tools', ['query' => 'PICK_FILE']);
        $this->assertSame(['second_exact'], array_column($first['matches'], 'name'));
        $filtered = $service->inspect($projected, 'scope', 'search_tools', ['query' => 'pick_file', 'server' => 'b', 'limit' => 100]);
        $this->assertSame(['direct'], array_column($filtered['matches'], 'name'));
        $limited = $service->inspect($projected, 'scope', 'search_tools', ['query' => "pick\tfile", 'limit' => 1]);
        $this->assertTrue($limited['truncated']);
        $this->assertSame(['second_exact'], array_column($limited['matches'], 'name'));
        $server = $service->inspect($projected, 'scope', 'describe_server', ['server' => 'a', 'limit' => 1]);
        $this->assertSame(\count($tools) - 1, $server['toolCount']);
        $this->assertTrue($server['truncated']);
        foreach (['forbidden', 'missing', 'bash'] as $name) {
            try {
                $service->inspect($projected, 'scope', 'describe_tool', ['name' => $name]);
                $this->fail('Only authorized MCP tools can be described.');
            } catch (McpDiscoveryNotAvailableException $e) {
                $this->assertSame('MCP tool not available.', $e->getMessage());
            }
        }
        // A refresh must replace metadata even when registration identities match.
        $store->write('scope', new McpToolCatalogDTO(runId: 'scope', servers: [
            'a' => new McpServerCatalogEntryDTO('a', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tools[0]], description: 'Refreshed protocol description', discovery: 'codemode'),
        ]));
        $registrar->registerUsingCatalogFrom('scope', 'scope');
        $this->assertStringContainsString('Refreshed protocol description', $service->project($active, 'scope')->modelContext ?? '');
        $registrar->registerUsingCatalogFrom('child', 'scope');
        $this->assertSame($active, $service->project($active, 'scope'));
        $this->assertSame($withoutCodeMode, $service->project($withoutCodeMode, 'child'));
        $store->write('scope', new McpToolCatalogDTO(runId: 'scope'));
        $registrar->registerUsingCatalogFrom('child', 'scope');
        $this->assertSame($active, $service->project($active, 'child'));
        $this->assertSame($active, $service->project($active, 'other-run'));
    }

    public function testConfiguredDescriptionRequiresFullRunScope(): void
    {
        $container = self::getContainer();
        $config = new McpConfigDTO(['fixture' => new McpServerDefinitionDTO(name: 'fixture', discovery: 'codemode', description: 'Configured summary')]);
        $catalog = $container->get(McpToolCatalogBuilder::class)->build($config, 'scope', 'hash', ['fixture' => [
            'status' => 'connected', 'transport' => 'stdio', 'description' => 'Protocol summary',
            'tools' => [['name' => 'public', 'inputSchema' => []], ['name' => 'private', 'inputSchema' => []]],
        ]]);
        $container->get(McpToolCatalogStoreInterface::class)->write('scope', $catalog);
        $container->get(McpToolRegistrar::class)->registerUsingCatalogFrom('scope', 'scope');
        $service = $container->get(McpDiscoveryService::class);
        $full = ['code_mode', 'fixture_public', 'fixture_private'];
        $partial = ['code_mode', 'fixture_public'];
        $fullContext = $service->project(new ActiveToolSet($full, $full), 'scope')->modelContext ?? '';
        $this->assertStringContainsString('fixture: Configured summary', $fullContext);
        $this->assertStringContainsString('PHP functions', $fullContext);
        $partialContext = $service->project(new ActiveToolSet($partial, $partial), 'scope')->modelContext ?? '';
        $this->assertStringContainsString('Server fixture provides tools like: fixture_public', $partialContext);
        $this->assertStringNotContainsString('summary', $partialContext);
        $this->assertStringNotContainsString('fixture_private', $partialContext);
    }

    public function testCatalogExclusionsSuppressBroadDescriptionEvenWithFullRunScope(): void
    {
        $container = self::getContainer();
        $config = new McpConfigDTO(['fixture' => new McpServerDefinitionDTO(name: 'fixture', excludeTools: ['secret'], discovery: 'codemode')]);
        $catalog = $container->get(McpToolCatalogBuilder::class)->build($config, 'filtered', 'hash', ['fixture' => [
            'status' => 'connected', 'transport' => 'stdio', 'description' => 'Provides secret capability',
            'tools' => [['name' => 'public', 'inputSchema' => []], ['name' => 'secret', 'inputSchema' => []]],
        ]]);
        $container->get(McpToolCatalogStoreInterface::class)->write('filtered', $catalog);
        $container->get(McpToolRegistrar::class)->registerUsingCatalogFrom('filtered', 'filtered');
        $active = new ActiveToolSet(['code_mode', 'fixture_public'], ['code_mode', 'fixture_public']);
        $service = $container->get(McpDiscoveryService::class);
        $projected = $service->project($active, 'filtered');
        $this->assertStringContainsString('Server fixture provides tools like: fixture_public', $projected->modelContext ?? '');
        $this->assertStringNotContainsString('secret', $projected->modelContext ?? '');
        $description = $service->inspect($active, 'filtered', 'describe_server', ['server' => 'fixture']);
        $this->assertStringNotContainsString('secret', json_encode($description, \JSON_THROW_ON_ERROR));
    }
}
