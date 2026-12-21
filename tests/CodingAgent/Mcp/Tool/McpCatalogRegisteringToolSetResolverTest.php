<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpServerAvailabilityEnum;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpTransportTypeEnum;
use Ineersa\CodingAgent\Mcp\Exception\McpDiscoveryNotAvailableException;
use Ineersa\CodingAgent\Mcp\Tool\McpCatalogRegisteringToolSetResolver;
use Ineersa\CodingAgent\Mcp\Tool\McpDiscoveryService;
use Ineersa\CodingAgent\Mcp\Tool\McpServerToolAvailability;
use Ineersa\CodingAgent\Mcp\Tool\McpToolInvoker;
use Ineersa\CodingAgent\Mcp\Tool\McpToolRegistrar;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\StubRunRelationshipReader;
use Ineersa\CodingAgent\Tool\CodingAgentToolSetResolver;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Test thesis 4: The ToolSetResolver wrapper calls registrar before
 * delegate resolves active names, so LLM-visible schema/allowlist
 * snapshots include catalog-backed MCP tools.
 *
 * Parent/main active toolsets must exclude MCP tools from availability=specific servers
 * while child runs keep full registration and rely on allowed_tools intersection.
 */
final class McpCatalogRegisteringToolSetResolverTest extends TestCase
{
    public function testPublicationCannotChangeAvailabilityOfRegisteredSnapshot(): void
    {
        $run = 'snapshot-run';
        $registry = new ToolRegistry();
        $a = new McpToolCatalogDTO(runId: $run, servers: [
            'websearch' => new McpServerCatalogEntryDTO('websearch', 'http', McpServerCatalogStatusEnum::CONNECTED, tools: [
                new McpToolDefinitionDTO('websearch_search', 'websearch', 'search', 'specific tool', []),
            ]),
        ]);
        $b = new McpToolCatalogDTO(runId: $run);
        $store = $this->createStub(McpToolCatalogStoreInterface::class);
        $store->method('read')->willReturnOnConsecutiveCalls($a, $b, $b, $b);
        $logger = new TestLogger();
        $registrar = new McpToolRegistrar($store, $registry, $this->makeInvoker(), $logger);
        $relationship = $this->metadataReader($run);
        $base = new CodingAgentToolSetResolver($registry);
        $resolver = $this->resolver($base, $registrar, $relationship, $logger, TestMcpConfigLoaderFactory::smokeLoader());
        $active = $resolver->resolve('registered', runId: $run);
        $this->assertSame([], $active->allowListNames);
        $this->assertSame([], $active->toolNames);
        $discovery = new McpDiscoveryService($registrar);
        $this->assertSame([], $discovery->searchTools($active, $run, 'search')->matches);
        $this->assertFalse($discovery->searchTools($active, $run, 'search')->truncated);
        // The tool is registered in A, but neither lookup may reveal it to main.
        foreach ([
            static fn () => $discovery->describeTool($active, $run, 'websearch_search'),
            static fn () => $discovery->describeServer($active, $run, 'websearch'),
        ] as $describe) {
            try {
                $describe();
                $this->fail('Specific-only metadata must remain unavailable before refresh.');
            } catch (McpDiscoveryNotAvailableException $error) {
                $this->assertStringContainsString('not available', $error->getMessage());
            }
        }
        $this->assertSame([], $resolver->resolve('registered', runId: $run)->allowListNames);
        $this->assertSame([], $registry->activeToolNames());
        $this->expectException(McpDiscoveryNotAvailableException::class);
        $discovery->describeTool($active, $run, 'websearch_search');
    }

    public function testRegistersMcpToolsBeforeDelegateResolve(): void
    {
        $registry = new ToolRegistry();

        // Inner resolver delegates to the registry directly
        $inner = new class($registry) implements ToolSetResolverInterface {
            public function __construct(private ToolRegistry $registry)
            {
            }

            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                return new ActiveToolSet(
                    toolNames: $this->registry->activeToolNames(),
                    allowListNames: $this->registry->activeToolNames(),
                    executionModes: [],
                );
            }
        };

        $catalog = new McpToolCatalogDTO(
            runId: 'run-xyz',
            servers: [
                'srv' => new McpServerCatalogEntryDTO(
                    serverName: 'srv',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'srv_calc',
                            serverName: 'srv',
                            mcpName: 'calc',
                            description: 'Calculator',
                            inputSchema: [],
                        ),
                    ],
                ),
            ],
        );

        $store = $this->makeStore(['run-xyz' => $catalog]);
        $registrar = new McpToolRegistrar($store, $registry, $this->makeInvoker(), new TestLogger());
        $wrapper = $this->resolver($inner, $registrar, $this->metadataReader('run-xyz'), new TestLogger());
        $result = $wrapper->resolve('toolset:run:run-xyz:turn:1', turnNo: 1, runId: 'run-xyz');

        $this->assertContains('srv_calc', $result->toolNames, 'MCP tool should be in resolved toolNames');
        $this->assertContains('srv_calc', $result->allowListNames, 'MCP tool should be in execution allowlist');
    }

    public function testUnknownRelationshipClearsThePreviousRunsMcpToolsBeforeFailing(): void
    {
        $registry = new ToolRegistry();
        $inner = new class($registry) implements ToolSetResolverInterface {
            public function __construct(private ToolRegistry $registry)
            {
            }

            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                return new ActiveToolSet(
                    toolNames: $this->registry->activeToolNames(),
                    allowListNames: $this->registry->activeToolNames(),
                    executionModes: [],
                );
            }
        };
        $catalog = new McpToolCatalogDTO(runId: 'run-a', servers: [
            'srv' => new McpServerCatalogEntryDTO('srv', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [
                new McpToolDefinitionDTO('srv_calc', 'srv', 'calc', 'Calculator', []),
            ]),
        ]);
        $registrar = new McpToolRegistrar($this->makeStore(['run-a' => $catalog]), $registry, $this->makeInvoker(), new TestLogger());
        $resolver = $this->resolver($inner, $registrar, StubRunRelationshipReader::topLevel('run-a'), new TestLogger());

        $this->assertContains('srv_calc', $resolver->resolve('toolset:run:run-a', runId: 'run-a')->toolNames);

        try {
            $resolver->resolve('toolset:run:run-b', runId: 'run-b');
            $this->fail('An unknown relationship must fail the resolve.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Operational relationship for run "run-b" is missing.', $e->getMessage());
        }

        $this->assertNull($registry->toolDefinition('srv_calc'));
        $this->assertNotContains('srv_calc', $registry->activeToolNames());
    }

    public function testDelegatesWithoutRegistrationWhenNoRunId(): void
    {
        $registry = new ToolRegistry();
        // Add a permanent tool so delegate always returns something
        $registry->registerTool(
            name: 'perm',
            description: 'Permanent',
            parametersJsonSchema: [],
            handler: new class {
                public function __invoke(array $arguments = []): string
                {
                    return 'perm';
                }
            },
            promptLine: 'perm: Perm',
        );

        $inner = new class($registry) implements ToolSetResolverInterface {
            public function __construct(private ToolRegistry $registry)
            {
            }

            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                return new ActiveToolSet(
                    toolNames: $this->registry->activeToolNames(),
                    allowListNames: $this->registry->activeToolNames(),
                    executionModes: [],
                );
            }
        };

        $store = $this->makeStore([]);
        $registrar = new McpToolRegistrar($store, $registry, $this->makeInvoker(), new TestLogger());
        $wrapper = $this->resolver($inner, $registrar, $this->metadataReader('unused'), new TestLogger());
        // null runId — registration should be skipped
        $result = $wrapper->resolve('toolset:run:unknown:turn:1');

        $this->assertSame(['perm'], $result->toolNames);
    }

    public function testNoOpWhenCatalogMissing(): void
    {
        $registry = new ToolRegistry();

        $inner = new class($registry) implements ToolSetResolverInterface {
            public function __construct(private ToolRegistry $registry)
            {
            }

            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                return new ActiveToolSet(
                    toolNames: $this->registry->activeToolNames(),
                    allowListNames: $this->registry->activeToolNames(),
                    executionModes: [],
                );
            }
        };

        // Store has no catalog — read returns null
        $store = $this->makeStore([]);
        $registrar = new McpToolRegistrar($store, $registry, $this->makeInvoker(), new TestLogger());
        $wrapper = $this->resolver($inner, $registrar, $this->metadataReader('no-catalog'), new TestLogger());
        $result = $wrapper->resolve('toolset:run:no-catalog:turn:1', turnNo: 1, runId: 'no-catalog');

        $this->assertSame([], $result->toolNames);
    }

    /**
     * Test: When registerForRun throws, the wrapper catches the exception,
     * logs a structured warning, and still delegates to the inner resolver.
     * The resolver contract requires returning an ActiveToolSet, not throwing.
     */
    public function testCatchesRegistrarExceptionAndDelegates(): void
    {
        $registry = new ToolRegistry();
        // Add a permanent tool so delegate returns something meaningful
        $registry->registerTool(
            name: 'perm',
            description: 'Permanent',
            parametersJsonSchema: [],
            handler: new class {
                public function __invoke(array $arguments = []): string
                {
                    return 'perm';
                }
            },
            promptLine: 'perm: Perm',
        );

        $inner = new class($registry) implements ToolSetResolverInterface {
            public function __construct(private ToolRegistry $registry)
            {
            }

            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                return new ActiveToolSet(
                    toolNames: $this->registry->activeToolNames(),
                    allowListNames: $this->registry->activeToolNames(),
                    executionModes: [],
                );
            }
        };

        // Store throws on read to simulate a catastrophic catalog failure
        $failingStore = new class implements McpToolCatalogStoreInterface {
            public function write(string $runId, McpToolCatalogDTO $catalog): void
            {
            }

            public function read(string $runId): ?McpToolCatalogDTO
            {
                throw new \RuntimeException('Catalog storage I/O failure');
            }
        };

        $logger = new TestLogger();
        $registrar = new McpToolRegistrar($failingStore, $registry, $this->makeInvoker(), $logger);
        $wrapper = $this->resolver($inner, $registrar, $this->metadataReader('run-fail'), $logger);

        // Must not throw — returns inner resolver result
        $result = $wrapper->resolve('toolset:failure:turn:1', turnNo: 1, runId: 'run-fail');

        $this->assertSame(['perm'], $result->toolNames, 'Inner resolver result should be returned');

        // Verify structured warning was logged
        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => 'warning' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'resolver.register_failed',
        ));
        $this->assertCount(1, $warnings, 'Expected one resolver.register_failed warning');
        $this->assertSame('run-fail', $warnings[0]['context']['run_id']);
        $this->assertSame('run-fail', $warnings[0]['context']['session_id']);
        $this->assertSame('RuntimeException', $warnings[0]['context']['error_class']);
        $this->assertStringContainsString('Catalog storage I/O failure', $warnings[0]['context']['error_message']);
    }

    public function testChildRunUsesOwnCatalogWhenPresentBeforeParentFallback(): void
    {
        $registry = new ToolRegistry();
        $inner = new class($registry) implements ToolSetResolverInterface {
            public function __construct(private ToolRegistry $registry)
            {
            }

            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                return new ActiveToolSet(
                    toolNames: $this->registry->activeToolNames(),
                    allowListNames: $this->registry->activeToolNames(),
                    executionModes: [],
                );
            }
        };

        $parentCatalog = $this->makeChildParentCatalogPair('srv_parent_only', 'srv_child_only');
        $store = $this->makeStore([
            'parent-run' => $parentCatalog['parent'],
            'child-run' => $parentCatalog['child'],
        ]);

        $registrar = new McpToolRegistrar($store, $registry, $this->makeInvoker(), new TestLogger());
        $wrapper = $this->resolver(
            $inner,
            $registrar,
            $this->metadataReaderForChild('child-run', 'parent-run'),
            new TestLogger(),
        );
        $result = $wrapper->resolve('toolset:run:child-run:turn:1', turnNo: 1, runId: 'child-run');

        $this->assertContains('srv_child_only', $result->toolNames);
        $this->assertNotContains('srv_parent_only', $result->toolNames);
    }

    public function testChildRunFallsBackToParentCatalogWhenChildCatalogMissing(): void
    {
        $registry = new ToolRegistry();
        $inner = new class($registry) implements ToolSetResolverInterface {
            public function __construct(private ToolRegistry $registry)
            {
            }

            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                return new ActiveToolSet(
                    toolNames: $this->registry->activeToolNames(),
                    allowListNames: $this->registry->activeToolNames(),
                    executionModes: [],
                );
            }
        };

        $pair = $this->makeChildParentCatalogPair('srv_parent_only', 'srv_child_only');
        $store = $this->makeStore(['parent-run' => $pair['parent']]);
        $registrar = new McpToolRegistrar($store, $registry, $this->makeInvoker(), new TestLogger());
        $wrapper = $this->resolver(
            $inner,
            $registrar,
            $this->metadataReaderForChild('child-run', 'parent-run'),
            new TestLogger(),
        );
        $result = $wrapper->resolve('toolset:run:child-run:turn:1', turnNo: 1, runId: 'child-run');

        $this->assertContains('srv_parent_only', $result->toolNames);
        $this->assertNotContains('srv_child_only', $result->toolNames);
    }

    public function testParentRunHidesSpecificAvailabilityMcpTools(): void
    {
        $parentRunId = 'parent-run-1';
        $resolver = $this->availabilityResolver($parentRunId, StubRunRelationshipReader::topLevel($parentRunId));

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
        $resolver = $this->availabilityResolver('123', StubRunRelationshipReader::topLevel('123'), unconfigured: ['removed' => false, 'given' => true]);

        $result = $resolver->resolve('toolset:run:123', runId: '123');

        $this->assertSame(['read', 'context7_resolve', 'given_lookup'], $result->toolNames);
        $this->assertSame(['read', 'context7_resolve', 'given_lookup'], $result->allowListNames);
        $this->assertSame(['read', 'context7_resolve', 'given_lookup'], array_keys($result->executionModes));
        $this->assertSame(['read', 'context7_resolve', 'given_lookup'], array_keys($result->timeoutSeconds));
    }

    public function testChildRunPassesThroughBeforeSubagentIntersection(): void
    {
        $parentRunId = 'parent-run-2';
        $childRunId = 'child-run-2';
        $resolver = $this->availabilityResolver($parentRunId, StubRunRelationshipReader::child($childRunId, $parentRunId));

        $result = $resolver->resolve('toolset:run:'.$childRunId, runId: $childRunId);

        $this->assertContains('websearch_search', $result->toolNames);
        $this->assertContains('context7_resolve', $result->toolNames);
    }

    public function testUnknownRunFailsClosed(): void
    {
        $resolver = $this->availabilityResolver('parent-run-3', StubRunRelationshipReader::empty());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Operational relationship for run "unknown-run" is missing.');

        $resolver->resolve('toolset:run:unknown-run', runId: 'unknown-run');
    }

    /**
     * @return array{parent: McpToolCatalogDTO, child: McpToolCatalogDTO}
     */
    public function testRepeatedResolveWithUnchangedCatalogKeepsHandlerIdentity(): void
    {
        $registry = new ToolRegistry();
        $inner = new class($registry) implements ToolSetResolverInterface {
            public function __construct(private ToolRegistry $registry)
            {
            }

            public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
            {
                return new ActiveToolSet(
                    toolNames: $this->registry->activeToolNames(),
                    allowListNames: $this->registry->activeToolNames(),
                    executionModes: [],
                );
            }
        };

        $catalog = new McpToolCatalogDTO(
            runId: 'run-xyz',
            servers: [
                'srv' => new McpServerCatalogEntryDTO(
                    serverName: 'srv',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'srv_calc',
                            serverName: 'srv',
                            mcpName: 'calc',
                            description: 'Calculator',
                            inputSchema: [],
                        ),
                    ],
                ),
            ],
        );

        $store = $this->makeStore(['run-xyz' => $catalog]);
        $registrar = new McpToolRegistrar($store, $registry, $this->makeInvoker(), new TestLogger());
        $wrapper = $this->resolver($inner, $registrar, $this->metadataReader('run-xyz'), new TestLogger());

        // Two LLM steps with an unchanged catalog: the resolver must not
        // churn the registered handler object.
        $wrapper->resolve('toolset:run:run-xyz:turn:1', turnNo: 1, runId: 'run-xyz');
        $firstHandler = $registry->toolDefinition('srv_calc')?->handler;

        $wrapper->resolve('toolset:run:run-xyz:turn:2', turnNo: 2, runId: 'run-xyz');
        $secondHandler = $registry->toolDefinition('srv_calc')?->handler;

        $this->assertNotNull($firstHandler);
        $this->assertSame($firstHandler, $secondHandler);
    }

    private function makeChildParentCatalogPair(string $parentToolName, string $childToolName): array
    {
        $makeCatalog = static function (string $runId, string $hatfieldName, string $mcpName): McpToolCatalogDTO {
            return new McpToolCatalogDTO(
                runId: $runId,
                servers: [
                    'srv' => new McpServerCatalogEntryDTO(
                        serverName: 'srv',
                        transport: 'stdio',
                        status: McpServerCatalogStatusEnum::CONNECTED,
                        tools: [
                            new McpToolDefinitionDTO(
                                hatfieldName: $hatfieldName,
                                serverName: 'srv',
                                mcpName: $mcpName,
                                description: 'MCP tool',
                                inputSchema: [],
                            ),
                        ],
                    ),
                ],
            );
        };

        return [
            'parent' => $makeCatalog('parent-run', $parentToolName, 'parent'),
            'child' => $makeCatalog('child-run', $childToolName, 'child'),
        ];
    }

    private function metadataReaderForChild(string $childRunId, string $parentRunId): RunRelationshipReaderInterface
    {
        return StubRunRelationshipReader::child($childRunId, $parentRunId);
    }

    private function makeInvoker(): McpToolInvoker
    {
        // McpToolInvoker is final and has autowired deps — Reflection is simplest
        // for registrar-only tests that never invoke the handler.
        return (new \ReflectionClass(McpToolInvoker::class))->newInstanceWithoutConstructor();
    }

    private function metadataReader(string $runId): RunRelationshipReaderInterface
    {
        return StubRunRelationshipReader::topLevel($runId);
    }

    private function makeStore(array $data): McpToolCatalogStoreInterface
    {
        return new class($data) implements McpToolCatalogStoreInterface {
            /** @param array<string, McpToolCatalogDTO> $data */
            public function __construct(private array $data)
            {
            }

            public function write(string $runId, McpToolCatalogDTO $catalog): void
            {
                $this->data[$runId] = $catalog;
            }

            public function read(string $runId): ?McpToolCatalogDTO
            {
                return $this->data[$runId] ?? null;
            }
        };
    }

    /**
     * The wrapper over $inner; by default `srv` is configured for every agent, so parent runs keep its tools.
     */
    private function resolver(ToolSetResolverInterface $inner, McpToolRegistrar $registrar, RunRelationshipReaderInterface $relationship, TestLogger $logger, ?McpConfigLoader $config = null): McpCatalogRegisteringToolSetResolver
    {
        $config ??= TestMcpConfigLoaderFactory::loaderForServers([
            'srv' => new McpServerDefinitionDTO('srv', url: 'https://example.test/mcp', transportType: McpTransportTypeEnum::HTTP, availability: McpServerAvailabilityEnum::All),
        ]);

        return new McpCatalogRegisteringToolSetResolver($inner, $registrar, $relationship, $config, new McpServerToolAvailability(), $logger);
    }

    /**
     * @param array<string, bool> $unconfigured Catalog servers no file configures, by name, each marked as the client's or not
     */
    private function availabilityResolver(string $parentRunId, StubRunRelationshipReader $relationshipReader, array $unconfigured = []): McpCatalogRegisteringToolSetResolver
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
                return new ActiveToolSet(
                    toolNames: $this->names,
                    allowListNames: $this->names,
                    executionModes: array_fill_keys($this->names, 'sequential'),
                    timeoutSeconds: array_fill_keys($this->names, 30),
                );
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

        $registrar = new McpToolRegistrar($catalogStore, new ToolRegistry(), $this->makeInvoker(), new TestLogger());

        return $this->resolver($inner, $registrar, $relationshipReader, new TestLogger(), TestMcpConfigLoaderFactory::smokeLoader());
    }
}
