<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Tool;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Tool\ToolExecutionMode;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Catalog\SessionFileMcpToolCatalogStore;
use Ineersa\CodingAgent\Mcp\Client\McpClientInvocationException;
use Ineersa\CodingAgent\Mcp\Client\McpConnectionManagerInterface;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpServerDiscoveryEnum;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandler;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandlerFactory;
use Ineersa\CodingAgent\Mcp\Tool\McpToolInvoker;
use Ineersa\CodingAgent\Mcp\Tool\McpToolRegistrar;
use Ineersa\CodingAgent\Tests\Support\McpResultMapperFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;

/**
 * Test thesis 1: A session catalog with connected server tools registers
 * MCP dynamic tools with correct Hatfield name, input schema, sequential
 * execution mode, and handler reverse mapping.
 *
 * Test thesis 2: Missing catalog is a no-op and stale MCP-owned dynamic
 * tools are removed without removing unrelated dynamic tools.
 *
 * Test thesis 3: Collided names are skipped with structured warning
 * while non-colliding tools register.
 */
final class McpToolRegistrarTest extends TestCase
{
    private ToolRegistry $registry;
    private TestLogger $logger;
    private StackToolExecutionContextAccessor $contextAccessor;

    /** @var array<string, McpToolCatalogDTO> */
    protected function setUp(): void
    {
        $this->registry = new ToolRegistry();
        $this->logger = new TestLogger();
        $this->contextAccessor = new StackToolExecutionContextAccessor();
    }

    /* ── Test thesis 1: Catalog tools become dynamic registry tools ── */

    public function testRegistersConnectedServerToolsAsDynamic(): void
    {
        $catalog = new McpToolCatalogDTO(
            runId: 'run-abc',
            servers: [
                'my-server' => new McpServerCatalogEntryDTO(
                    serverName: 'my-server',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'my_server_read',
                            serverName: 'my-server',
                            mcpName: 'read',
                            description: 'Read a file',
                            inputSchema: ['type' => 'object', 'properties' => ['path' => ['type' => 'string']]],
                        ),
                    ],
                ),
            ],
        );

        $store = $this->makeCatalogStore(['run-abc' => $catalog]);
        $registrar = new McpToolRegistrar($store, $this->registry, $this->makeHandlerFactory(), $this->logger);

        $registrar->registerUsingCatalogFrom('run-abc', 'run-abc');

        $names = $this->registry->activeToolNames();
        $this->assertContains('my_server_read', $names, 'MCP tool should appear in active names');

        $definitions = $this->registry->activeToolDefinitions();
        $this->assertCount(1, $definitions);
        $def = $definitions[0];
        $this->assertSame('my_server_read', $def->name);
        $this->assertSame('Read a file', $def->description);
        $this->assertSame(['type' => 'object', 'properties' => ['path' => ['type' => 'string']]], $def->parametersJsonSchema);
        $this->assertSame(ToolExecutionMode::Sequential, $def->executionMode);

        // Handler reverse mapping
        $this->assertInstanceOf(McpToolHandler::class, $def->handler);
        $this->assertSame('my-server', $def->handler->serverName);
        $this->assertSame('read', $def->handler->mcpName);
    }

    public function testHandlerThrowsStructuredToolCallException(): void
    {
        $throwingInvoker = $this->makeThrowingInvoker(
            new \UnexpectedValueException('MCP reply could not be decoded'),
        );
        $handler = new McpToolHandler('my-server', 'read', $throwingInvoker);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('MCP tool "read" (server "my-server"): UnexpectedValueException: MCP reply could not be decoded');

        $this->contextAccessor->with(
            new ToolContext('run-1', 1, 'tc1', 'my_server_read', new NullCancellationToken(), 30),
            static fn () => ($handler)(['path' => 'test.txt']),
        );
    }

    public function testHandlerExceptionPreservesRetryabilityFromInvoker(): void
    {
        $transportError = new TransportException('Connection reset');
        $connectionError = new McpClientInvocationException('Connection wrapper', previous: $transportError);
        $throwingInvoker = $this->makeThrowingInvoker($connectionError);
        $handler = new McpToolHandler('my-server', 'read', $throwingInvoker);

        try {
            $this->contextAccessor->with(
                new ToolContext('run-1', 1, 'tc1', 'my_server_read', new NullCancellationToken(), 30),
                static fn () => ($handler)([]),
            );
            $this->fail('Expected ToolCallException');
        } catch (ToolCallException $e) {
            $this->assertSame('MCP tool "read" (server "my-server"): '.TransportException::class.': Connection reset', $e->getMessage());
            $this->assertTrue($e->retryable());
            $this->assertSame('If the operation is safe to repeat, retry the MCP tool call after the connection recovers.', $e->hint());
            $this->assertInstanceOf(ToolCallException::class, $e->getPrevious());
            $this->assertSame($connectionError, $e->getPrevious()->getPrevious());
            $this->assertSame($transportError, $connectionError->getPrevious());
        }
    }

    public function testUsesDescriptionFallbackWhenEmpty(): void
    {
        $catalog = new McpToolCatalogDTO(
            runId: 'run-x',
            servers: [
                'srv' => new McpServerCatalogEntryDTO(
                    serverName: 'srv',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'srv_tool',
                            serverName: 'srv',
                            mcpName: 'tool',
                            description: '',  // empty
                            inputSchema: [],
                        ),
                    ],
                ),
            ],
        );

        $store = $this->makeCatalogStore(['run-x' => $catalog]);
        $registrar = new McpToolRegistrar($store, $this->registry, $this->makeHandlerFactory(), $this->logger);

        $registrar->registerUsingCatalogFrom('run-x', 'run-x');

        $defs = $this->registry->activeToolDefinitions();
        $this->assertCount(1, $defs);
        // Fallback description must be non-empty (registry rejects empty)
        $this->assertNotEmpty($defs[0]->description);
        $this->assertStringContainsString('MCP tool', $defs[0]->description);
        $this->assertStringContainsString('srv', $defs[0]->description);
    }

    public function testSkipsFailedServerEntries(): void
    {
        $catalog = new McpToolCatalogDTO(
            runId: 'run-fail',
            servers: [
                'conn' => new McpServerCatalogEntryDTO(
                    serverName: 'conn',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'conn_tool',
                            serverName: 'conn',
                            mcpName: 'tool',
                            description: 'Connected tool',
                            inputSchema: [],
                        ),
                    ],
                ),
                'fail' => new McpServerCatalogEntryDTO(
                    serverName: 'fail',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::FAILED,
                    errorMessage: 'Server unreachable',
                    tools: [],
                ),
            ],
        );

        $store = $this->makeCatalogStore(['run-fail' => $catalog]);
        $registrar = new McpToolRegistrar($store, $this->registry, $this->makeHandlerFactory(), $this->logger);

        $registrar->registerUsingCatalogFrom('run-fail', 'run-fail');

        $names = $this->registry->activeToolNames();
        $this->assertCount(1, $names, 'Only connected server tools should register');
        $this->assertSame('conn_tool', $names[0]);
    }

    /* ── Test thesis 2: Missing catalog / stale cleanup ── */

    public function testMissingCatalogIsNoOp(): void
    {
        $store = $this->makeCatalogStore([]); // empty — read returns null
        $registrar = new McpToolRegistrar($store, $this->registry, $this->makeHandlerFactory(), $this->logger);

        $registrar->registerUsingCatalogFrom('nonexistent', 'nonexistent');

        $this->assertSame([], $this->registry->activeToolNames());
        $this->assertCount(0, $this->logger->records);
    }

    public function testRemovesOnlyOwnedDynamicToolsOnReRegistration(): void
    {
        // First registration adds MCP tools
        $catalog1 = new McpToolCatalogDTO(
            runId: 'run-1',
            servers: [
                'srv' => new McpServerCatalogEntryDTO(
                    serverName: 'srv',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'srv_x',
                            serverName: 'srv',
                            mcpName: 'x',
                            description: 'Tool X',
                            inputSchema: [],
                        ),
                    ],
                ),
            ],
        );

        // Use a mutable store so the registrar sees catalog updates across calls.
        $storeData = ['run-1' => $catalog1];
        $store = $this->makeMutableStore($storeData);
        $registrar = new McpToolRegistrar($store, $this->registry, $this->makeHandlerFactory(), $this->logger);
        $registrar->registerUsingCatalogFrom('run-1', 'run-1');
        $this->assertContains('srv_x', $this->registry->activeToolNames());

        // Add an unrelated dynamic tool directly to the registry
        $unrelatedHandler = $this->dummyHandler();
        $this->registry->addDynamicTool(
            name: 'unrelated',
            description: 'Unrelated',
            parametersJsonSchema: [],
            handler: $unrelatedHandler,
        );
        $this->assertContains('unrelated', $this->registry->activeToolNames());

        // Second registration with a different catalog (only tool Y)
        $catalog2 = new McpToolCatalogDTO(
            runId: 'run-2',
            servers: [
                'srv' => new McpServerCatalogEntryDTO(
                    serverName: 'srv',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'srv_y',
                            serverName: 'srv',
                            mcpName: 'y',
                            description: 'Tool Y',
                            inputSchema: [],
                        ),
                    ],
                ),
            ],
        );
        $storeData['run-2'] = $catalog2;
        $registrar->registerUsingCatalogFrom('run-2', 'run-2');

        $names = $this->registry->activeToolNames();
        $this->assertNotContains('srv_x', $names, 'Stale MCP-owned tool should be removed');
        $this->assertContains('srv_y', $names, 'New MCP-owned tool should be registered');
        $this->assertContains('unrelated', $names, 'Unrelated dynamic tool should survive');
    }

    /* ── Test thesis 3: Collision handling ── */

    public function testSkipsCollidedToolNameAndLogsWarning(): void
    {
        // Register a permanent tool that will collide with the MCP tool name
        $this->registry->registerTool(
            name: 'collision_target',
            description: 'Permanent tool',
            parametersJsonSchema: [],
            handler: $this->dummyHandler(),
            promptLine: 'collision_target: Perm',
        );

        $catalog = new McpToolCatalogDTO(
            runId: 'run-collide',
            servers: [
                'srv1' => new McpServerCatalogEntryDTO(
                    serverName: 'srv1',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'collision_target',  // collides with permanent
                            serverName: 'srv1',
                            mcpName: 'target',
                            description: 'Collision',
                            inputSchema: [],
                        ),
                        new McpToolDefinitionDTO(
                            hatfieldName: 'srv1_good',
                            serverName: 'srv1',
                            mcpName: 'good',
                            description: 'Non-colliding',
                            inputSchema: [],
                        ),
                    ],
                ),
            ],
        );

        $store = $this->makeCatalogStore(['run-collide' => $catalog]);
        $registrar = new McpToolRegistrar($store, $this->registry, $this->makeHandlerFactory(), $this->logger);

        $registrar->registerUsingCatalogFrom('run-collide', 'run-collide');

        $names = $this->registry->activeToolNames();
        $this->assertContains('collision_target', $names, 'Permanent tool should remain');
        $this->assertContains('srv1_good', $names, 'Non-colliding MCP tool should register');

        // Verify collision warning
        $warnings = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'warning' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'tool.collision',
        ));
        $this->assertCount(1, $warnings, 'Expected one collision warning');
        $this->assertSame('srv1', $warnings[0]['context']['server_name']);
        $this->assertSame('target', $warnings[0]['context']['mcp_tool_name']);
        $this->assertSame('collision_target', $warnings[0]['context']['hatfield_tool_name']);
        $this->assertSame('tool_name_collision', $warnings[0]['context']['reason']);
        $this->assertSame('run-collide', $warnings[0]['context']['run_id']);
        $this->assertSame('run-collide', $warnings[0]['context']['session_id']);
        $this->assertSame('tool.collision', $warnings[0]['context']['event_type']);
    }

    public function testCollisionWithUnrelatedDynamicToolIsAlsoSkipped(): void
    {
        // Add an unrelated dynamic tool (not MCP-owned)
        $this->registry->addDynamicTool(
            name: 'existing_dynamic',
            description: 'Already here',
            parametersJsonSchema: [],
            handler: $this->dummyHandler(),
        );

        $catalog = new McpToolCatalogDTO(
            runId: 'run-dyn-collide',
            servers: [
                'srv' => new McpServerCatalogEntryDTO(
                    serverName: 'srv',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'existing_dynamic',  // collides with unrelated dynamic
                            serverName: 'srv',
                            mcpName: 'tool',
                            description: 'Collision',
                            inputSchema: [],
                        ),
                    ],
                ),
            ],
        );

        $store = $this->makeCatalogStore(['run-dyn-collide' => $catalog]);
        $registrar = new McpToolRegistrar($store, $this->registry, $this->makeHandlerFactory(), $this->logger);

        $registrar->registerUsingCatalogFrom('run-dyn-collide', 'run-dyn-collide');

        // Only the unrelated dynamic should be present
        $names = $this->registry->activeToolNames();
        $this->assertSame(['existing_dynamic'], $names);

        // Collision warning logged
        $warnings = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'warning' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'tool.collision',
        ));
        $this->assertCount(1, $warnings);
        $this->assertSame('run-dyn-collide', $warnings[0]['context']['run_id']);
        $this->assertSame('run-dyn-collide', $warnings[0]['context']['session_id']);
        $this->assertSame('tool.collision', $warnings[0]['context']['event_type']);
    }

    /**
     * Test: A permanent tool hidden by visibility filtering (allowlist
     * excluding its name) bypasses the toolDefinition() collision pre-check
     * (which returns null for hidden tools), but addDynamicTool still throws
     * because the permanent tool exists.  The registrar must catch that
     * exception and skip the collided tool while still registering non-
     * colliding tools from the same server.
     *
     * This exercises the catch-and-continue path in registerOneTool for
     * hidden permanent-tool collisions.
     */
    public function testSkipsHiddenPermanentCollisionAndLogsWarning(): void
    {
        // Register a permanent tool, then hide it via exclusions so
        // toolDefinition() returns null but addDynamicTool still throws.
        $this->registry->registerTool(
            name: 'hidden_perm',
            description: 'Hidden permanent tool',
            parametersJsonSchema: [],
            handler: $this->dummyHandler(),
            promptLine: 'hidden_perm: Hidden',
        );
        $this->registry->setExcludedToolNames(['hidden_perm']);

        $catalog = new McpToolCatalogDTO(
            runId: 'run-hidden',
            servers: [
                'srv' => new McpServerCatalogEntryDTO(
                    serverName: 'srv',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'hidden_perm',  // collides with hidden permanent
                            serverName: 'srv',
                            mcpName: 'hidden',
                            description: 'Collision',
                            inputSchema: [],
                        ),
                        new McpToolDefinitionDTO(
                            hatfieldName: 'srv_good',
                            serverName: 'srv',
                            mcpName: 'good',
                            description: 'Non-colliding',
                            inputSchema: [],
                        ),
                    ],
                ),
            ],
        );

        $store = $this->makeCatalogStore(['run-hidden' => $catalog]);
        $registrar = new McpToolRegistrar($store, $this->registry, $this->makeHandlerFactory(), $this->logger);

        $registrar->registerUsingCatalogFrom('run-hidden', 'run-hidden');

        // hidden_perm should NOT be registered as a dynamic tool
        // (the collision was caught); but srv_good should be registered.
        $names = $this->registry->activeToolNames();
        // hidden_perm is excluded from visibility but srv_good should be visible.
        $this->assertNotContains('hidden_perm', $names, 'Hidden permanent should not appear in active names');
        $this->assertContains('srv_good', $names, 'Non-colliding MCP tool should register and be visible');

        // Verify register_failed warning was logged with run_id/session_id
        $warnings = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'warning' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'tool.register_failed',
        ));
        $this->assertCount(1, $warnings, 'Expected one register_failed warning for hidden collision');
        $this->assertSame('hidden_perm', $warnings[0]['context']['hatfield_tool_name']);
        $this->assertSame('srv', $warnings[0]['context']['server_name']);
        $this->assertSame('run-hidden', $warnings[0]['context']['run_id']);
        $this->assertSame('run-hidden', $warnings[0]['context']['session_id']);
        $this->assertSame('tool.register_failed', $warnings[0]['context']['event_type']);
    }

    /* ── Test thesis 4: Idempotent synchronization for unchanged catalogs ── */

    public function testUnchangedCatalogRegistrationPreservesHandlerIdentity(): void
    {
        $catalog = new McpToolCatalogDTO(
            runId: 'run-1',
            servers: [
                'srv' => new McpServerCatalogEntryDTO(
                    serverName: 'srv',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'srv_x',
                            serverName: 'srv',
                            mcpName: 'x',
                            description: 'Tool X',
                            inputSchema: ['type' => 'object', 'properties' => ['p' => ['type' => 'string']]],
                        ),
                    ],
                ),
            ],
        );

        $storeData = ['run-1' => $catalog];
        $store = $this->makeMutableStore($storeData);
        $registrar = new McpToolRegistrar($store, $this->registry, $this->makeHandlerFactory(), $this->logger);

        $registrar->registerUsingCatalogFrom('run-1', 'run-1');
        $firstHandler = $this->registry->toolDefinition('srv_x')?->handler;
        $this->assertNotNull($firstHandler);

        // Same catalog on the next LLM step: no remove/re-register churn.
        $registrar->registerUsingCatalogFrom('run-1', 'run-1');
        $secondHandler = $this->registry->toolDefinition('srv_x')?->handler;

        $this->assertSame($firstHandler, $secondHandler, 'Unchanged catalog must preserve the registered handler object');
    }

    public function testChangedCatalogReplacesHandlers(): void
    {
        $catalog1 = new McpToolCatalogDTO(
            runId: 'run-1',
            servers: [
                'srv' => new McpServerCatalogEntryDTO(
                    serverName: 'srv',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'srv_x',
                            serverName: 'srv',
                            mcpName: 'x',
                            description: 'Tool X',
                            inputSchema: [],
                        ),
                    ],
                ),
            ],
        );
        $catalog2 = new McpToolCatalogDTO(
            runId: 'run-2',
            servers: [
                'srv' => new McpServerCatalogEntryDTO(
                    serverName: 'srv',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'srv_x',
                            serverName: 'srv',
                            mcpName: 'x',
                            description: 'Tool X updated',
                            inputSchema: [],
                        ),
                    ],
                ),
            ],
        );

        $storeData = ['run-1' => $catalog1];
        $store = $this->makeMutableStore($storeData);
        $registrar = new McpToolRegistrar($store, $this->registry, $this->makeHandlerFactory(), $this->logger);

        $registrar->registerUsingCatalogFrom('run-1', 'run-1');
        $firstHandler = $this->registry->toolDefinition('srv_x')?->handler;

        $storeData['run-2'] = $catalog2;
        $registrar->registerUsingCatalogFrom('run-2', 'run-2');
        $secondHandler = $this->registry->toolDefinition('srv_x')?->handler;

        $this->assertNotSame($firstHandler, $secondHandler, 'Changed catalog must re-create the handler');
        $this->assertSame('Tool X updated', $this->registry->toolDefinition('srv_x')?->description);
    }

    public function testOutputSchemaOnlyCatalogUpdateReplacesDefinition(): void
    {
        $makeCatalog = static fn (?array $schema): McpToolCatalogDTO => new McpToolCatalogDTO(
            runId: 'run-1',
            servers: [
                'srv' => new McpServerCatalogEntryDTO(
                    serverName: 'srv',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [new McpToolDefinitionDTO('srv_x', 'srv', 'x', 'Tool X', [], $schema)],
                ),
            ],
        );
        $project = TestDirectoryIsolation::createProjectTempDir('mcp-output-schema');
        try {
            $store = new SessionFileMcpToolCatalogStore($project);
            $store->write('run-1', $makeCatalog(null));
            $registrar = new McpToolRegistrar($store, $this->registry, $this->makeHandlerFactory(), $this->logger);
            $registrar->registerUsingCatalogFrom('run-1', 'run-1');
            $first = $this->registry->toolDefinition('srv_x');
            $this->assertNotNull($first);
            $this->assertNull($first->outputJsonSchema);

            $schema = [
                'properties' => [
                    'object' => ['const' => new \stdClass()],
                    'list' => ['const' => []],
                    'numericKeys' => ['const' => (object) ['zero', 'one']],
                ],
            ];
            $expected = '{"properties":{"object":{"const":{}},"list":{"const":[]},"numericKeys":{"const":{"0":"zero","1":"one"}}}}';
            $store->write('run-1', $makeCatalog($schema));
            $reloaded = $store->read('run-1');
            $this->assertNotNull($reloaded);
            $this->assertSame($expected, json_encode($reloaded->servers['srv']->tools[0]->outputSchema, \JSON_THROW_ON_ERROR));

            $registrar->registerUsingCatalogFrom('run-1', 'run-1');
            $second = $this->registry->toolDefinition('srv_x');
            $this->assertNotSame($first, $second);
            $this->assertSame('Tool X', $second?->description);
            $this->assertSame($expected, json_encode($second?->outputJsonSchema, \JSON_THROW_ON_ERROR));

            $registrar->registerUsingCatalogFrom('run-1', 'run-1');
            $this->assertSame($second, $this->registry->toolDefinition('srv_x'));

            $schema['properties']['object']['const'] = [];
            $store->write('run-1', $makeCatalog($schema));
            $registrar->registerUsingCatalogFrom('run-1', 'run-1');
            $this->assertNotSame($second, $this->registry->toolDefinition('srv_x'));
        } finally {
            TestDirectoryIsolation::removeDirectory($project);
        }
    }

    public function testMissingCatalogAfterRegistrationRemovesOwnedTools(): void
    {
        $catalog = new McpToolCatalogDTO(
            runId: 'run-1',
            servers: [
                'srv' => new McpServerCatalogEntryDTO(
                    serverName: 'srv',
                    transport: 'stdio',
                    status: McpServerCatalogStatusEnum::CONNECTED,
                    tools: [
                        new McpToolDefinitionDTO(
                            hatfieldName: 'srv_x',
                            serverName: 'srv',
                            mcpName: 'x',
                            description: 'Tool X',
                            inputSchema: [],
                        ),
                    ],
                ),
            ],
        );

        $storeData = ['run-1' => $catalog];
        $store = $this->makeMutableStore($storeData);
        $registrar = new McpToolRegistrar($store, $this->registry, $this->makeHandlerFactory(), $this->logger);

        $registrar->registerUsingCatalogFrom('run-1', 'run-1');
        $this->assertContains('srv_x', $this->registry->activeToolNames());

        // Catalog disappears (e.g. run switch to a run without a catalog):
        // stale MCP tools must be removed, not silently retained.
        unset($storeData['run-1']);
        $registrar->registerUsingCatalogFrom('run-1', 'run-1');

        $this->assertSame([], $this->registry->activeToolNames());
    }

    public function testDirectServerToolsGetAGeneratedFunctionAndCodemodeOnesNone(): void
    {
        $tool = static fn (string $server, string $name): McpToolDefinitionDTO => new McpToolDefinitionDTO($server.'_'.$name, $server, $name, 'Tool '.$name, ['type' => 'object', 'properties' => ['q' => ['type' => 'string']], 'required' => ['q']]);
        $data = ['123' => new McpToolCatalogDTO(runId: '123', servers: [
            'web-search' => new McpServerCatalogEntryDTO('web-search', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('web-search', 'query')]),
            'big' => new McpServerCatalogEntryDTO('big', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('big', 'lookup')], discovery: McpServerDiscoveryEnum::CodeMode),
        ])];
        $registrar = new McpToolRegistrar($this->makeMutableStore($data), $this->registry, $this->makeHandlerFactory(), $this->logger);

        $registrar->registerUsingCatalogFrom('123', '123');

        $this->assertStringEndsWith("\nfunction web_search_query(string \$q)", (string) $this->registry->toolDefinition('web-search_query')?->runtimeDefinition);
        $this->assertNull($this->registry->toolDefinition('big_lookup')?->runtimeDefinition);
        $this->assertNotNull($this->registry->toolDefinition('big_lookup'), 'A codemode server keeps its tools, reached through mcp_tool()');
        $this->assertSame(['web-search_query'], array_keys($this->registry->runtimeDefinitions(['web-search_query', 'big_lookup'])));

        // A changed discovery setting alone changes the registration.
        $data['123'] = new McpToolCatalogDTO(runId: '123', servers: [
            'web-search' => new McpServerCatalogEntryDTO('web-search', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('web-search', 'query')], discovery: McpServerDiscoveryEnum::CodeMode),
        ]);
        $registrar->registerUsingCatalogFrom('123', '123');
        $this->assertNull($this->registry->toolDefinition('web-search_query')?->runtimeDefinition);
    }

    public function testAFunctionNameAlreadyTakenIsReportedAndNeverShadowed(): void
    {
        $tool = static fn (string $hatfieldName, string $server): McpToolDefinitionDTO => new McpToolDefinitionDTO($hatfieldName, $server, 'x', 'Tool', ['type' => 'object']);
        $this->registry->registerTool('session_store', 'Permanent', $this->dummyHandler(), 'session_store');
        $data = ['123' => new McpToolCatalogDTO(runId: '123', servers: [
            'a-b' => new McpServerCatalogEntryDTO('a-b', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('a-b_c', 'a-b')]),
            // Each maps to a function name already taken: by the MCP tool above, a PHP function, a bootstrap helper, a tool.
            'a' => new McpServerCatalogEntryDTO('a', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('a_b_c', 'a')]),
            'array' => new McpServerCatalogEntryDTO('array', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('array_map', 'array')]),
            'mcp' => new McpServerCatalogEntryDTO('mcp', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('mcp_tool', 'mcp')]),
            'session' => new McpServerCatalogEntryDTO('session', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('session-store', 'session')]),
            // A PHP reserved word cannot name a function at all.
            'words' => new McpServerCatalogEntryDTO('words', 'stdio', McpServerCatalogStatusEnum::CONNECTED, tools: [$tool('list', 'words')]),
        ])];
        $registrar = new McpToolRegistrar($this->makeMutableStore($data), $this->registry, $this->makeHandlerFactory(), $this->logger);

        $registrar->registerUsingCatalogFrom('123', '123');

        $this->assertSame(['a-b_c'], array_keys($this->registry->runtimeDefinitions(['a-b_c', 'a_b_c', 'array_map', 'mcp_tool', 'session-store', 'list'])));
        foreach (['a_b_c', 'array_map', 'mcp_tool', 'session-store', 'list'] as $name) {
            $this->assertNotNull($this->registry->toolDefinition($name), $name.' stays reachable through mcp_tool()');
        }
        $collisions = array_values(array_filter($this->logger->records, static fn (array $record): bool => 'tool.function_collision' === ($record['context']['event_type'] ?? null)));
        $this->assertSame(['a_b_c', 'array_map', 'mcp_tool', 'session_store', 'list'], array_column(array_column($collisions, 'context'), 'function_name'));
        $this->assertSame('MCP tool "a_b_c" (server "a") has no code mode function: a_b_c() is already the MCP tool "a-b_c"; call it with mcp_tool().', $collisions[0]['message']);
        $this->assertSame('warning', $collisions[0]['level']);
    }

    private function makeHandlerFactory(): McpToolHandlerFactory
    {
        // McpToolInvoker is final with autowired deps — Reflection is simplest
        // for registrar-only tests that never actually invoke the handler.
        $invoker = (new \ReflectionClass(McpToolInvoker::class))->newInstanceWithoutConstructor();

        return new McpToolHandlerFactory($invoker);
    }

    private function makeThrowingInvoker(\Throwable $exception): McpToolInvoker
    {
        $resultMapper = McpResultMapperFixture::create($this->createStub(ToolPayloadStoreInterface::class));

        $stubManager = new class($exception) implements McpConnectionManagerInterface {
            public function __construct(private \Throwable $exception)
            {
            }

            public function discover(string $runId, ?callable $onServerDiscovered = null, array $clientServers = []): array
            {
                return [];
            }

            public function discoverServer(string $runId, McpServerDefinitionDTO $server): array
            {
                throw new \LogicException('Unexpected single-server discovery');
            }

            public function disconnectAll(string $runId): void
            {
            }

            public function callTool(string $runId, string $serverName, string $toolName, array $arguments = [], ?CancellationTokenInterface $cancellationToken = null, ?int $timeoutSeconds = null): array
            {
                throw $this->exception;
            }
        };

        return new McpToolInvoker(
            $stubManager,
            $this->contextAccessor,
            $resultMapper,
            $this->logger,
        );
    }

    /* ── Helpers ── */

    /**
     * @param array<string, McpToolCatalogDTO> $data runId → catalog
     */
    private function makeCatalogStore(array $data): McpToolCatalogStoreInterface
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
     * @param array<string, McpToolCatalogDTO> $data runId → catalog (reference)
     */
    private function makeMutableStore(array &$data): McpToolCatalogStoreInterface
    {
        return new class($data) implements McpToolCatalogStoreInterface {
            /** @param array<string, McpToolCatalogDTO> $data */
            public function __construct(private array &$data)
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

    private function dummyHandler(): object
    {
        return new class {
            public function __invoke(array $arguments = []): string
            {
                return 'dummy';
            }
        };
    }
}
