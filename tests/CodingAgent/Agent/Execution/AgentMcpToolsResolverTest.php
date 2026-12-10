<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Agent\Execution;

use Ineersa\CodingAgent\Agent\Execution\AgentMcpToolsResolver;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpConfigDTO;
use Ineersa\CodingAgent\Mcp\Config\McpServerAvailabilityEnum;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpTransportTypeEnum;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Thesis: without catalog + availability + mcp: selector expansion, child/parent MCP exposure cannot be enforced.
 */
#[CoversClass(AgentMcpToolsResolver::class)]
final class AgentMcpToolsResolverTest extends TestCase
{
    public function testOmittedToolsInheritsOnlyGlobalAvailabilityServers(): void
    {
        $resolver = $this->createResolver();
        $result = $resolver->resolve(null, 'parent-run');

        $this->assertSame([], $result['non_mcp_tools']);
        $this->assertSame(['context7_resolve'], $result['mcp_runtime_tools']);
        $this->assertSame(['context7_resolve', 'websearch_search'], $result['catalog_mcp_runtime_tools']);
        $this->assertSame('inherited_global', $result['mcp_policy']['mode']);
    }

    public function testExplicitToolsInheritGlobalAvailabilityServers(): void
    {
        $resolver = $this->createResolver();
        $result = $resolver->resolve(['read', 'bash'], 'parent-run');

        $this->assertSame(['read', 'bash'], $result['non_mcp_tools']);
        $this->assertSame(['context7_resolve'], $result['mcp_runtime_tools']);
        $this->assertSame('inherited_global', $result['mcp_policy']['mode']);
        $this->assertSame(['context7_resolve'], $result['mcp_policy']['tools']);
    }

    public function testRawCatalogRuntimeNamesCannotBypassSpecificAvailability(): void
    {
        $resolver = $this->createResolver();
        $result = $resolver->resolve(['read', 'websearch_search', 'custom'], 'parent-run');

        $this->assertSame(['read', 'custom'], $result['non_mcp_tools']);
        $this->assertSame(['context7_resolve'], $result['mcp_runtime_tools']);
        $this->assertSame('inherited_global', $result['mcp_policy']['mode']);
    }

    public function testMcpDenySelectorWinsOverAllOtherSelectors(): void
    {
        $resolver = $this->createResolver();
        $result = $resolver->resolve(['read', 'mcp:*', 'mcp:websearch_search', 'mcp:-'], 'parent-run');

        $this->assertSame(['read'], $result['non_mcp_tools']);
        $this->assertSame([], $result['mcp_runtime_tools']);
        $this->assertSame('none', $result['mcp_policy']['mode']);
        $this->assertSame([], $result['mcp_policy']['tools']);
    }

    public function testMcpStarKeepsOnlyGlobalAvailabilityTools(): void
    {
        $resolver = $this->createResolver();
        $result = $resolver->resolve(['mcp:*'], 'parent-run');

        $this->assertSame(['context7_resolve'], $result['mcp_runtime_tools']);
        $this->assertNotContains('websearch_search', $result['mcp_runtime_tools']);
        $this->assertSame('all', $result['mcp_policy']['mode']);
        $this->assertSame(['context7_resolve'], $result['mcp_policy']['tools']);
    }

    public function testMcpStarCombinedWithSpecificSelectorAddsOnlySelectedTools(): void
    {
        $resolver = $this->createResolver([
            'websearch' => ['websearch_search', 'websearch_open'],
        ]);
        $result = $resolver->resolve(['mcp:*', 'mcp:websearch_search'], 'parent-run');

        $this->assertSame(['context7_resolve', 'websearch_search'], $result['mcp_runtime_tools']);
        $this->assertNotContains('websearch_open', $result['mcp_runtime_tools']);
        $this->assertSame('specific', $result['mcp_policy']['mode']);
    }

    public function testConcreteAndTerminalStarPrefixSelectorsIncludeGlobalTools(): void
    {
        $resolver = $this->createResolver();
        // Terminal-star is the only prefix wildcard; trailing `_` alone is no longer special.
        $result = $resolver->resolve(['mcp:websearch_search', 'mcp:context7_*'], 'parent-run');

        $this->assertSame(['context7_resolve', 'websearch_search'], $result['mcp_runtime_tools']);
        $this->assertSame('specific', $result['mcp_policy']['mode']);
    }

    public function testTrailingUnderscoreSelectorIsExactNotPrefix(): void
    {
        // Hand-built catalog name ending `_` proves the grammar: no terminal star => exact only.
        // Old production code would expand `mcp:websearch_` as a prefix over every websearch_* tool.
        $resolver = $this->createResolver([
            'websearch' => ['websearch_', 'websearch_search'],
        ]);

        $result = $resolver->resolve(['mcp:websearch_'], 'parent-run');

        $this->assertSame(['context7_resolve', 'websearch_'], $result['mcp_runtime_tools']);
        $this->assertNotContains('websearch_search', $result['mcp_runtime_tools']);
        $this->assertSame('specific', $result['mcp_policy']['mode']);
    }

    public function testEmbeddedOrMultipleStarsAreNotGlobs(): void
    {
        $resolver = $this->createResolver();

        $embedded = $resolver->resolve(['mcp:web*search_search'], 'parent-run');
        $this->assertSame(['context7_resolve'], $embedded['mcp_runtime_tools']);
        $this->assertNotContains('websearch_search', $embedded['mcp_runtime_tools']);

        $multi = $resolver->resolve(['mcp:websearch**'], 'parent-run');
        $this->assertSame(['context7_resolve'], $multi['mcp_runtime_tools']);
        $this->assertNotContains('websearch_search', $multi['mcp_runtime_tools']);
    }

    /**
     * A server the client gave the run is in the catalog of the run and in no file: a child can select its tools,
     * and a child that omits its tools inherits them as it does those of a configured server every agent may use.
     */
    public function testAServerTheClientGaveTheRunIsExposedToAChildAsAConfiguredOne(): void
    {
        // datadog is in the catalog and in no file: the catalog of a run whose client gave that server.
        $resolver = $this->createResolver(['datadog' => ['datadog_logs_search']], clientServers: ['datadog']);

        $selected = $resolver->resolve(['bash', 'mcp:datadog_*'], 'parent-run');
        $this->assertSame(['bash'], $selected['non_mcp_tools']);
        $this->assertSame(['context7_resolve', 'datadog_logs_search'], $selected['mcp_runtime_tools']);
        $this->assertSame('specific', $selected['mcp_policy']['mode']);

        $all = $resolver->resolve(['mcp:*'], 'parent-run');
        $this->assertSame(['context7_resolve', 'datadog_logs_search'], $all['mcp_runtime_tools']);

        $inherited = $resolver->resolve(['bash'], 'parent-run');
        $this->assertSame(['context7_resolve', 'datadog_logs_search'], $inherited['mcp_runtime_tools']);
        $this->assertSame(
            ['context7_resolve', 'websearch_search', 'datadog_logs_search'],
            $inherited['catalog_mcp_runtime_tools'],
            'Known as MCP by name, so that a child that omits its tools gets it through the policy and not around it',
        );
        // Named, with its description, for the child's mcp_servers context.
        $this->assertSame(['datadog' => 'Given by the client'], $inherited['client_servers']);
    }

    /**
     * A configured server taken out of the files while the run's catalog still lists it is neither configured
     * nor the client's: a child gets none of its tools, as before clients could give servers.
     */
    public function testAServerNoLongerConfiguredIsNotTakenForOneTheClientGave(): void
    {
        $resolver = $this->createResolver(['removed' => ['removed_lookup']], runId: '123');

        foreach ([null, ['bash'], ['mcp:*']] as $tools) {
            $result = $resolver->resolve($tools, '123');
            $this->assertSame(['context7_resolve'], $result['mcp_runtime_tools']);
            $this->assertSame([], $result['client_servers']);
        }
        $this->assertContains('removed_lookup', $resolver->resolve(['bash'], '123')['catalog_mcp_runtime_tools'], 'Still known as MCP by name, so it cannot leak around the policy');
    }

    /**
     * @param array<string, list<string>>|null $extraServerTools When non-null, provided server entries replace that server's default catalog runtime-name list (array_replace top-level semantics)
     */
    private function createResolver(?array $extraServerTools = null, array $clientServers = [], string $runId = 'parent-run'): AgentMcpToolsResolver
    {
        $defaultServerTools = [
            'context7' => ['context7_resolve'],
            'websearch' => ['websearch_search'],
        ];
        $serverTools = null === $extraServerTools
            ? $defaultServerTools
            : array_replace($defaultServerTools, $extraServerTools);

        $servers = [];
        foreach ($serverTools as $serverName => $hatfieldNames) {
            $toolDefs = [];
            foreach ($hatfieldNames as $hatfieldName) {
                $toolDefs[] = new McpToolDefinitionDTO(
                    hatfieldName: $hatfieldName,
                    serverName: $serverName,
                    mcpName: $hatfieldName,
                    description: $hatfieldName,
                    inputSchema: ['type' => 'object'],
                );
            }
            $servers[$serverName] = McpServerCatalogEntryDTO::fromArray([
                'serverName' => $serverName,
                'transport' => 'http',
                'status' => McpServerCatalogStatusEnum::CONNECTED->value,
                'tools' => array_map(static fn (McpToolDefinitionDTO $tool): array => $tool->toArray(), $toolDefs),
                'description' => \in_array($serverName, $clientServers, true) ? 'Given by the client' : null,
                'client' => \in_array($serverName, $clientServers, true),
            ]);
        }

        $catalog = new McpToolCatalogDTO(
            runId: $runId,
            generatedAt: '2026-01-01T00:00:00Z',
            configHash: 'hash',
            servers: $servers,
        );

        $catalogStore = $this->createStub(McpToolCatalogStoreInterface::class);
        $catalogStore->method('read')->willReturn($catalog);

        $config = new McpConfigDTO(servers: [
            'context7' => new McpServerDefinitionDTO(
                name: 'context7',
                url: 'https://example.test/mcp',
                transportType: McpTransportTypeEnum::HTTP,
                availability: McpServerAvailabilityEnum::All,
            ),
            'websearch' => new McpServerDefinitionDTO(
                name: 'websearch',
                url: 'https://example.test/sse',
                transportType: McpTransportTypeEnum::HTTP,
                availability: McpServerAvailabilityEnum::Specific,
            ),
        ]);

        $loader = TestMcpConfigLoaderFactory::loaderForServers($config->servers);

        return new AgentMcpToolsResolver($catalogStore, $loader);
    }
}
