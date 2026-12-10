<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Tool\McpParentAvailabilityToolSetResolver;
use Ineersa\CodingAgent\Mcp\Tool\McpServerToolAvailability;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandlerFactory;
use Ineersa\CodingAgent\Mcp\Tool\McpToolInvoker;
use Ineersa\CodingAgent\Mcp\Tool\McpToolRegistrar;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\StubRunRelationshipReader;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Thesis: parent/main active toolsets must exclude MCP tools from availability=specific servers
 * while child runs keep full registration and rely on allowed_tools intersection.
 */
#[CoversClass(McpParentAvailabilityToolSetResolver::class)]
final class McpParentAvailabilityToolSetResolverTest extends TestCase
{
    public function testParentRunHidesSpecificAvailabilityMcpTools(): void
    {
        $parentRunId = 'parent-run-1';
        $resolver = $this->createResolver($parentRunId, StubRunRelationshipReader::topLevel($parentRunId));

        $result = $resolver->resolve('toolset:run:'.$parentRunId, runId: $parentRunId);

        $this->assertSame(['read', 'context7_resolve'], $result->toolNames);
        $this->assertNotContains('websearch_search', $result->toolNames);
    }

    /**
     * A configured server taken out of the files is hidden as a specific one is, while the catalog still lists it;
     * one the client gave the run is offered to it.
     */
    public function testParentRunHidesAServerNoLongerConfiguredAndOffersOneTheClientGave(): void
    {
        $resolver = $this->createResolver('123', StubRunRelationshipReader::topLevel('123'), unconfigured: ['removed' => false, 'given' => true]);

        $result = $resolver->resolve('toolset:run:123', runId: '123');

        $this->assertSame(['read', 'context7_resolve', 'given_lookup'], $result->toolNames);
        $this->assertSame(['read', 'context7_resolve', 'given_lookup'], $result->allowListNames);
    }

    public function testChildRunPassesThroughBeforeSubagentIntersection(): void
    {
        $parentRunId = 'parent-run-2';
        $childRunId = 'child-run-2';
        $resolver = $this->createResolver($parentRunId, StubRunRelationshipReader::child($childRunId, $parentRunId));

        $result = $resolver->resolve('toolset:run:'.$childRunId, runId: $childRunId);

        $this->assertContains('websearch_search', $result->toolNames);
        $this->assertContains('context7_resolve', $result->toolNames);
    }

    public function testUnknownRunFailsClosed(): void
    {
        $resolver = $this->createResolver('parent-run-3', StubRunRelationshipReader::empty());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Operational relationship for run "unknown-run" is missing.');

        $resolver->resolve('toolset:run:unknown-run', runId: 'unknown-run');
    }

    /**
     * @param array<string, bool> $unconfigured Catalog servers no file configures, by name, each marked as the client's or not
     */
    private function createResolver(string $parentRunId, StubRunRelationshipReader $relationshipReader, array $unconfigured = []): McpParentAvailabilityToolSetResolver
    {
        $names = ['read', 'context7_resolve', 'websearch_search'];
        foreach ($unconfigured as $server => $_) {
            $names[] = $server.'_lookup';
        }
        $inner = new readonly class($names) implements ToolSetResolverInterface {
            /** @param list<string> $names */
            public function __construct(private array $names)
            {
            }

            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                return new ActiveToolSet(toolNames: $this->names, allowListNames: $this->names, executionModes: []);
            }
        };
        $extra = [];
        foreach ($unconfigured as $server => $client) {
            $extra[$server] = new McpServerCatalogEntryDTO($server, 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [
                new McpToolDefinitionDTO($server.'_lookup', $server, 'lookup', 'd', ['type' => 'object']),
            ], client: $client);
        }

        $catalog = new McpToolCatalogDTO(
            runId: $parentRunId,
            generatedAt: 't',
            configHash: 'h',
            servers: [
                'context7' => new McpServerCatalogEntryDTO('context7', 'http', McpServerCatalogStatusEnum::CONNECTED, tools: [
                    new McpToolDefinitionDTO('context7_resolve', 'context7', 'resolve', 'd', ['type' => 'object']),
                ]),
                'websearch' => new McpServerCatalogEntryDTO('websearch', 'http', McpServerCatalogStatusEnum::CONNECTED, tools: [
                    new McpToolDefinitionDTO('websearch_search', 'websearch', 'search', 'd', ['type' => 'object']),
                ]),
                ...$extra,
            ],
        );

        $catalogStore = $this->createStub(McpToolCatalogStoreInterface::class);
        $catalogStore->method('read')->willReturnCallback(static function (string $runId) use ($parentRunId, $catalog): ?McpToolCatalogDTO {
            return $parentRunId === $runId ? $catalog : null;
        });

        $invoker = (new \ReflectionClass(McpToolInvoker::class))->newInstanceWithoutConstructor();
        $registrar = new McpToolRegistrar($catalogStore, new ToolRegistry(), new McpToolHandlerFactory($invoker), new NullLogger());
        $registrar->registerUsingCatalogFrom($parentRunId, $parentRunId);

        return new McpParentAvailabilityToolSetResolver(
            inner: $inner,
            relationshipReader: $relationshipReader,
            registrar: $registrar,
            configLoader: TestMcpConfigLoaderFactory::smokeLoader(),
            availability: new McpServerToolAvailability(),
        );
    }
}
