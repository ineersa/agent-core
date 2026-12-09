<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Handler;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Contract\DTO\RunOperationalStatusDTO;
use Ineersa\AgentCore\Contract\RunOperationalStatusReaderInterface;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Domain\Run\RunStatus;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\AgentCore\Tests\Support\TestMessageBus;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Auth\McpAuthenticatorFactory;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogEntryDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogBuilder;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Catalog\SessionFileMcpToolCatalogStore;
use Ineersa\CodingAgent\Mcp\Client\McpConnectionManager;
use Ineersa\CodingAgent\Mcp\Client\McpConnectionManagerInterface;
use Ineersa\CodingAgent\Mcp\Client\McpSdkClientFactory;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpTransportTypeEnum;
use Ineersa\CodingAgent\Mcp\Handler\McpInitializeSessionHandler;
use Ineersa\CodingAgent\Mcp\McpSessionLifecycleDispatcher;
use Ineersa\CodingAgent\Mcp\Message\McpDisconnectSessionCommand;
use Ineersa\CodingAgent\Mcp\Message\McpInitializeSessionCommand;
use Ineersa\CodingAgent\Mcp\Message\McpRefreshCatalogCommand;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandlerFactory;
use Ineersa\CodingAgent\Mcp\Tool\McpToolInvoker;
use Ineersa\CodingAgent\Mcp\Tool\McpToolRegistrar;
use Ineersa\CodingAgent\Runtime\InProcess\InMemoryRuntimeEventSink;
use Ineersa\CodingAgent\Runtime\Protocol\RuntimeEventTypeEnum;
use Ineersa\CodingAgent\Runtime\Stream\StdoutRuntimeEventSink;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\McpResultMapperFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Ineersa\CodingAgent\Tool\ToolRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

/**
 * Test thesis 1: Initialize with empty config emits structured info log and
 * writes an empty catalog (invalidates stale tools from previous discovery).
 *
 * Test thesis 2: Invalid MCP config (broken JSON) is non-fatal — the
 * handler logs a warning with error_class + error_message, writes an empty
 * catalog, and does not throw.  The log must never leak raw config,
 * env values, headers, or tokens.
 *
 * Test thesis 3: Refresh catalog on failure invalidates stale tools by
 * writing an empty catalog and logging a warning — does NOT silently
 * preserve the previous catalog.
 *
 * Test thesis 4: Disconnect handler delegates to connection manager.
 *
 * Test thesis 5: Raw config content and embedded secret values (api_key,
 * sk-secret-test-abc123) must not leak into structured log context on
 * config parse failure.  Assertions use the exact secret fixture value,
 * not broad substrings like 'token' that can match benign filesystem paths.
 *
 * Constructs the handler manually (no kernel boot) so TestLogger can
 * capture exact log records for assertion.
 */
class McpInitializeSessionHandlerTest extends TestCase
{
    private string $projectDir;
    private TestLogger $logger;
    private InMemoryRuntimeEventSink $sink;
    private TestMcpCatalogStore $catalogStore;
    private McpInitializeSessionHandler $handler;

    protected function setUp(): void
    {
        $this->projectDir = TestDirectoryIsolation::createProjectTempDir('mcp-handler-v2');
        TestDirectoryIsolation::createHatfieldTree($this->projectDir);

        $pathResolver = new SettingsPathResolver(
            appRoot: $this->projectDir,
            homeDir: $this->projectDir,
        );

        $configLoader = TestMcpConfigLoaderFactory::create($pathResolver, $this->projectDir);

        $this->catalogStore = new TestMcpCatalogStore();

        // Use a no-op connection manager stub implementing the interface.
        // Connection/discovery is tested separately with real SDK fixtures.
        $connectionManager = $this->createStub(McpConnectionManagerInterface::class);

        $this->logger = new TestLogger();
        $this->sink = new InMemoryRuntimeEventSink();
        $this->handler = new McpInitializeSessionHandler(
            $configLoader,
            $connectionManager,
            $this->catalogStore,
            $this->logger,
            new McpToolCatalogBuilder($this->logger),
            $this->sink,
            new StdoutRuntimeEventSink(),
            new Serializer([new ObjectNormalizer()]),
            $this->idleStatusReader(),
        );
    }

    protected function tearDown(): void
    {
        TestDirectoryIsolation::removeDirectory($this->projectDir);
    }

    public function testInitializeEmptyConfigLogsStructuredInfoAndWritesEmptyCatalog(): void
    {
        $command = new McpInitializeSessionCommand(
            runId: 'test-run-abc',
            reason: 'start_run',
            correlationId: 'corr-001',
        );

        ($this->handler)($command);

        // Verify info log
        $infoRecords = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'info' === $r['level'],
        ));
        $this->assertGreaterThanOrEqual(1, $infoRecords, 'Expected at least one info log');

        // Find the session.initialize log
        $initLogs = array_values(array_filter(
            $infoRecords,
            static fn (array $r): bool => ($r['context']['mcp_event'] ?? '') === 'session.initialize',
        ));
        $this->assertCount(1, $initLogs);
        $this->assertSame(0, $initLogs[0]['context']['enabled_server_count']);
        $this->assertSame('start_run', $initLogs[0]['context']['reason']);

        // Verify catalog was written (empty)
        $this->assertTrue($this->catalogStore->wasWritten, 'Catalog should be written even for empty config');
        $this->assertSame('test-run-abc', $this->catalogStore->lastRunId);
        $this->assertNotNull($this->catalogStore->lastCatalog);
        $this->assertCount(0, $this->catalogStore->lastCatalog->servers);
    }

    public function testInvalidConfigLogsWarningWithoutThrowing(): void
    {
        // Write broken JSON containing a secret-like value so we can
        // assert that raw config content — and embedded secrets — never
        // leak into the structured log context.  The file is intentionally
        // not valid JSON (extra garbage after closing brace).
        $brokenConfig = '{"api_key": "sk-secret-test-abc123"} x {broken';
        file_put_contents($this->projectDir.'/.hatfield/mcp.json', $brokenConfig);

        $command = new McpInitializeSessionCommand(
            runId: 'test-run-bad',
            reason: 'start_run',
            correlationId: 'corr-bad',
        );

        // Must not throw — MCP is optional infrastructure.
        ($this->handler)($command);

        $warnings = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'warning' === $r['level'],
        ));
        $this->assertCount(1, $warnings, 'Expected one warning for config failure');

        $warn = $warnings[0];
        $this->assertStringContainsString('MCP initialize failed', $warn['message']);

        $ctx = $warn['context'];
        $this->assertSame('mcp', $ctx['component']);
        $this->assertSame('session.initialize', $ctx['mcp_event']);
        $this->assertArrayHasKey('error_class', $ctx);
        $this->assertArrayHasKey('error_message', $ctx);

        // Verify no raw config, env, or secret values leak into the log.
        // Assert against the specific secret value and config key that
        // appeared in the broken fixture, not against a broad substring
        // like 'token' that can match benign filesystem paths.
        $contextJson = json_encode($ctx, \JSON_THROW_ON_ERROR);
        $lower = strtolower($contextJson);
        $this->assertStringNotContainsString('{broken', $contextJson, 'Broken JSON must not appear in log context');
        $this->assertStringNotContainsString('sk-secret-test-abc123', $lower, 'Embedded secret must not appear in log context');
        $this->assertStringNotContainsString('api_key', $lower, 'Config key must not appear in log context');

        // On config failure, an empty catalog must be written to invalidate
        // any previously-discovered tools.
        $this->assertTrue($this->catalogStore->wasWritten);
        $this->assertCount(0, $this->catalogStore->lastCatalog->servers);
    }

    public function testInitializeHandlesAttachReasonProperly(): void
    {
        $command = new McpInitializeSessionCommand(
            runId: 'test-run-attach',
            reason: 'attach',
            correlationId: 'corr-attach',
        );

        ($this->handler)($command);

        $infoRecords = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'info' === $r['level'],
        ));
        $initLogs = array_values(array_filter(
            $infoRecords,
            static fn (array $r): bool => ($r['context']['mcp_event'] ?? '') === 'session.initialize',
        ));
        $this->assertCount(1, $initLogs);
        $this->assertSame('attach', $initLogs[0]['context']['reason']);
    }

    public function testRefreshCatalogFailureInvalidatesCatalog(): void
    {
        // Write broken JSON to trigger refresh failure
        file_put_contents($this->projectDir.'/.hatfield/mcp.json', '{broken');

        $message = new McpRefreshCatalogCommand(
            runId: 'test-run-cat-fail',
            correlationId: 'corr-fail',
        );

        $this->handler->onRefreshCatalog($message);

        // Should log a warning
        $warnings = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'warning' === $r['level'],
        ));
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('catalog invalidated', $warnings[0]['message']);

        // On refresh failure, an empty catalog MUST be written to invalidate
        // any previously-discovered tools.  Stale tools must never silently
        // survive a refresh failure.
        $this->assertTrue($this->catalogStore->wasWritten, 'Catalog should be written (invalidated) on refresh failure');
        $this->assertNotNull($this->catalogStore->lastCatalog);
        $this->assertCount(0, $this->catalogStore->lastCatalog->servers, 'Empty catalog on refresh failure');
    }

    public function testRefreshCatalogLogsStructuredInfo(): void
    {
        $message = new McpRefreshCatalogCommand(
            runId: 'test-run-cat',
            correlationId: 'corr-cat',
        );

        $this->handler->onRefreshCatalog($message);

        $infoRecords = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'info' === $r['level'],
        ));
        $refreshLogs = array_values(array_filter(
            $infoRecords,
            static fn (array $r): bool => ($r['context']['mcp_event'] ?? '') === 'catalog.refresh',
        ));
        $this->assertCount(1, $refreshLogs);
        $this->assertSame('test-run-cat', $refreshLogs[0]['context']['run_id']);
        $this->assertSame('corr-cat', $refreshLogs[0]['context']['correlation_id']);
    }

    public function testHandlerErrorLogRedactsSecretsInExceptionMessage(): void
    {
        // Use a stub manager that throws an exception with a bearer token
        $stubManager = $this->createStub(McpConnectionManagerInterface::class);
        $stubManager->method('discover')->willThrowException(
            new \RuntimeException('HTTP 401: Authorization: Bearer top-secret-token-abc123 not valid'),
        );

        // Configure a valid server so discovery is attempted
        $mcpConfig = [
            'mcpServers' => [
                'secret-server' => [
                    'command' => \PHP_BINARY,
                    'args' => [__DIR__.'/../Fixtures/stdio-echo-server.php'],
                    'timeoutMs' => 10000,
                    'startupTimeoutMs' => 10000,
                ],
            ],
        ];
        file_put_contents(
            $this->projectDir.'/.hatfield/mcp.json',
            json_encode($mcpConfig, \JSON_PRETTY_PRINT),
        );

        $handler = new McpInitializeSessionHandler(
            TestMcpConfigLoaderFactory::create(
                new SettingsPathResolver($this->projectDir, $this->projectDir),
                $this->projectDir,
            ),
            $stubManager,
            $this->catalogStore,
            $this->logger,
            new McpToolCatalogBuilder($this->logger),
            $this->sink,
            new StdoutRuntimeEventSink(),
            new Serializer([new ObjectNormalizer()]),
            $this->idleStatusReader(),
        );

        $command = new McpInitializeSessionCommand(
            runId: 'test-run-secret',
            reason: 'start_run',
            correlationId: 'corr-secret',
        );

        ($handler)($command);

        // Catalog should be empty (config failure after exception)
        $this->assertTrue($this->catalogStore->wasWritten);
        $this->assertCount(0, $this->catalogStore->lastCatalog->servers);

        // The warning log must NOT contain the raw bearer token
        $warnings = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'warning' === $r['level'],
        ));

        // Find the initialize-failed warning
        $initWarnings = array_values(array_filter(
            $warnings,
            static fn (array $r): bool => str_contains($r['message'], 'MCP initialize failed'),
        ));

        if ([] !== $initWarnings) {
            $logJson = json_encode($initWarnings, \JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString(
                'top-secret-token-abc123',
                $logJson,
                'Raw bearer token must not appear in log context',
            );
            $this->assertStringNotContainsString(
                'Authorization: Bearer top-secret',
                $logJson,
                'Raw authorization header must not appear in log',
            );
        }
    }

    /**
     * Test thesis 7: Partial catalog is written after each server's
     * discovery result is known, so successful servers become visible
     * before slow/failing servers finish.  This prevents a single slow
     * STDIO server from blocking tool visibility for fast HTTP servers.
     */
    public function testPartialCatalogWrittenDuringDiscovery(): void
    {
        $mcpConfig = [
            'mcpServers' => [
                'fast-http' => [
                    'url' => 'http://127.0.0.1:19123/mcp',
                    'timeoutMs' => 5000,
                ],
                'slow-stdio' => [
                    'command' => \PHP_BINARY,
                    'args' => [__DIR__.'/../Fixtures/stdio-echo-server.php'],
                    'timeoutMs' => 10000,
                    'startupTimeoutMs' => 10000,
                ],
            ],
        ];
        file_put_contents(
            $this->projectDir.'/.hatfield/mcp.json',
            json_encode($mcpConfig, \JSON_PRETTY_PRINT),
        );

        // Create a mock connection manager that simulates sequential
        // discovery with the callback invoked after each server.
        $stubManager = $this->createStub(McpConnectionManagerInterface::class);
        $stubManager->method('discover')
            ->willReturnCallback(static function (string $runId, ?callable $onServerDiscovered = null) {
                // First server succeeds — callback fires with 1 server
                $results = [
                    'fast-http' => [
                        'status' => 'connected',
                        'transport' => 'http',
                        'tools' => [
                            ['name' => 'search', 'description' => 'Search the web', 'inputSchema' => []],
                        ],
                    ],
                ];
                if (null !== $onServerDiscovered) {
                    $onServerDiscovered($results);
                }

                // Second server fails AFTER the first callback already
                // published the partial catalog.
                $results['slow-stdio'] = [
                    'status' => 'failed',
                    'transport' => 'stdio',
                    'tools' => [],
                    'errorMessage' => 'Request timed out',
                ];
                if (null !== $onServerDiscovered) {
                    $onServerDiscovered($results);
                }

                return $results;
            });

        $handler = new McpInitializeSessionHandler(
            TestMcpConfigLoaderFactory::create(
                new SettingsPathResolver($this->projectDir, $this->projectDir),
                $this->projectDir,
            ),
            $stubManager,
            $this->catalogStore,
            $this->logger,
            new McpToolCatalogBuilder($this->logger),
            $this->sink,
            new StdoutRuntimeEventSink(),
            new Serializer([new ObjectNormalizer()]),
            $this->idleStatusReader(),
        );

        $command = new McpInitializeSessionCommand(
            runId: 'test-run-partial',
            reason: 'start_run',
            correlationId: 'corr-partial',
        );
        ($handler)($command);

        // The catalog was written in order: partial(1 server) → partial(2 servers) → final(2 servers).
        $this->assertCount(3, $this->catalogStore->writeLog, 'Expected 3 writes: 2 partial + 1 final');

        // First write: only fast-http is present, slow-stdio hasn't been
        // discovered yet. This is the partial catalog that would make
        // HTTP tools visible before STDIO discovery completes.
        $firstWrite = $this->catalogStore->writeLog[0];
        $this->assertSame('test-run-partial', $firstWrite['runId']);
        $firstServers = $firstWrite['catalog']->servers;
        $this->assertCount(1, $firstServers, 'First partial write: only fast-http before slow-stdio result');
        $this->assertArrayHasKey('fast-http', $firstServers);
        $this->assertSame('connected', $firstServers['fast-http']->status->value);
        $this->assertCount(1, $firstServers['fast-http']->tools);
        $this->assertArrayNotHasKey('slow-stdio', $firstServers,
            'Slow server must NOT appear in first partial catalog');

        // Second write: both servers present (second server failed)
        $secondWrite = $this->catalogStore->writeLog[1];
        $secondServers = $secondWrite['catalog']->servers;
        $this->assertCount(2, $secondServers, 'Second write: both servers present');
        $this->assertArrayHasKey('fast-http', $secondServers);
        $this->assertArrayHasKey('slow-stdio', $secondServers);
        $this->assertSame('failed', $secondServers['slow-stdio']->status->value);

        // Final write matches the final discovery results
        $finalWrite = $this->catalogStore->writeLog[2];
        $this->assertSame('test-run-partial', $finalWrite['runId']);
        $this->assertCount(2, $finalWrite['catalog']->servers);

        // Partial-write debug logs should be present
        $partialLogs = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'debug' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'catalog.partial_written',
        ));
        $this->assertCount(2, $partialLogs, 'Expected 2 partial-write debug logs');
    }

    /**
     * Test thesis 8: Refresh handler also publishes partial catalogs
     * incrementally during rediscovery.
     */
    public function testRefreshCatalogPublishesPartialCatalogs(): void
    {
        $mcpConfig = [
            'mcpServers' => [
                'server-a' => [
                    'url' => 'http://127.0.0.1:19123/mcp',
                    'timeoutMs' => 5000,
                ],
            ],
        ];
        file_put_contents(
            $this->projectDir.'/.hatfield/mcp.json',
            json_encode($mcpConfig, \JSON_PRETTY_PRINT),
        );

        $stubManager = $this->createStub(McpConnectionManagerInterface::class);
        $stubManager->method('discover')
            ->willReturnCallback(static function (string $runId, ?callable $onServerDiscovered = null) {
                $results = [
                    'server-a' => [
                        'status' => 'connected',
                        'transport' => 'http',
                        'tools' => [
                            ['name' => 'tool', 'description' => 'A tool', 'inputSchema' => []],
                        ],
                    ],
                ];
                if (null !== $onServerDiscovered) {
                    $onServerDiscovered($results);
                }

                return $results;
            });

        $handler = new McpInitializeSessionHandler(
            TestMcpConfigLoaderFactory::create(
                new SettingsPathResolver($this->projectDir, $this->projectDir),
                $this->projectDir,
            ),
            $stubManager,
            $this->catalogStore,
            $this->logger,
            new McpToolCatalogBuilder($this->logger),
            $this->sink,
            new StdoutRuntimeEventSink(),
            new Serializer([new ObjectNormalizer()]),
            $this->idleStatusReader(),
        );

        $message = new McpRefreshCatalogCommand(
            runId: 'test-run-refresh-partial',
            correlationId: 'corr-refresh-partial',
        );
        $this->handler = $handler;
        $handler->onRefreshCatalog($message);

        // Partial write + final write = 2 writes
        $this->assertCount(2, $this->catalogStore->writeLog, 'Expected 2 writes: 1 partial + 1 final');

        $partialLogs = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'debug' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'catalog.partial_written',
        ));
        $this->assertCount(1, $partialLogs);
    }

    public function testRefreshCatalogDisconnectsBeforeDiscoverAndBumpsGeneration(): void
    {
        $mcpConfig = [
            'mcpServers' => [
                'server-a' => [
                    'url' => 'http://127.0.0.1:19123/mcp',
                    'timeoutMs' => 5000,
                ],
            ],
        ];
        file_put_contents(
            $this->projectDir.'/.hatfield/mcp.json',
            json_encode($mcpConfig, \JSON_PRETTY_PRINT),
        );

        $this->catalogStore->write('test-run-order', McpToolCatalogDTO::empty('test-run-order', 3));

        $callOrder = [];
        $manager = $this->createMock(McpConnectionManagerInterface::class);
        $manager->expects($this->once())
            ->method('disconnectAll')
            ->with('test-run-order')
            ->willReturnCallback(static function () use (&$callOrder): void {
                $callOrder[] = 'disconnectAll';
            });
        $manager->expects($this->once())
            ->method('discover')
            ->with('test-run-order', $this->callback(static fn ($cb): bool => null !== $cb))
            ->willReturnCallback(static function (string $runId, ?callable $onServerDiscovered = null) use (&$callOrder): array {
                $callOrder[] = 'discover';
                $results = [
                    'server-a' => [
                        'status' => 'connected',
                        'transport' => 'http',
                        'tools' => [
                            ['name' => 'tool', 'description' => 'A tool', 'inputSchema' => []],
                        ],
                    ],
                ];
                if (null !== $onServerDiscovered) {
                    $onServerDiscovered($results);
                }

                return $results;
            });

        $handler = new McpInitializeSessionHandler(
            TestMcpConfigLoaderFactory::create(
                new SettingsPathResolver($this->projectDir, $this->projectDir),
                $this->projectDir,
            ),
            $manager,
            $this->catalogStore,
            $this->logger,
            new McpToolCatalogBuilder($this->logger),
            $this->sink,
            new StdoutRuntimeEventSink(),
            new Serializer([new ObjectNormalizer()]),
            $this->idleStatusReader(),
        );

        $handler->onRefreshCatalog(new McpRefreshCatalogCommand(
            runId: 'test-run-order',
            correlationId: 'corr-order',
        ));

        $this->assertSame(['disconnectAll', 'discover'], $callOrder);
        $this->assertGreaterThanOrEqual(2, \count($this->catalogStore->writeLog));
        $partial = $this->catalogStore->writeLog[\count($this->catalogStore->writeLog) - 2]['catalog'];
        $final = $this->catalogStore->writeLog[\count($this->catalogStore->writeLog) - 1]['catalog'];
        $this->assertSame(4, $partial->generation, 'Partial write must bump prev+1');
        $this->assertSame(4, $final->generation, 'Final write must keep the same bumped generation');
        $this->assertCount(1, $final->servers);
    }

    public function testRefreshCatalogFailureWritesEmptyCatalogWithBumpedGeneration(): void
    {
        $this->catalogStore->write('test-run-fail-gen', McpToolCatalogDTO::empty('test-run-fail-gen', 5));
        file_put_contents($this->projectDir.'/.hatfield/mcp.json', '{broken');

        $manager = $this->createMock(McpConnectionManagerInterface::class);
        $manager->expects($this->once())->method('disconnectAll')->with('test-run-fail-gen');
        $manager->expects($this->never())->method('discover');

        $handler = new McpInitializeSessionHandler(
            TestMcpConfigLoaderFactory::create(
                new SettingsPathResolver($this->projectDir, $this->projectDir),
                $this->projectDir,
            ),
            $manager,
            $this->catalogStore,
            $this->logger,
            new McpToolCatalogBuilder($this->logger),
            $this->sink,
            new StdoutRuntimeEventSink(),
            new Serializer([new ObjectNormalizer()]),
            $this->idleStatusReader(),
        );

        $handler->onRefreshCatalog(new McpRefreshCatalogCommand(
            runId: 'test-run-fail-gen',
            correlationId: 'corr-fail-gen',
        ));

        $this->assertNotNull($this->catalogStore->lastCatalog);
        $this->assertCount(0, $this->catalogStore->lastCatalog->servers);
        $this->assertSame(6, $this->catalogStore->lastCatalog->generation);
        $events = iterator_to_array($this->sink->drain('test-run-fail-gen'));
        $this->assertCount(1, $events);
        [$event] = $events;
        $this->assertSame('mcp_refresh_failed', $event->payload['kind']);
        $this->assertSame('corr-fail-gen', $event->payload['metadata']['correlation_id']);
        $this->assertStringContainsString('Syntax error', $event->payload['text']);
    }

    public function testTargetRefreshReplacesEntryInPlace(): void
    {
        file_put_contents($this->projectDir.'/.hatfield/mcp.json', '{"mcpServers":{"first":{"url":"https://example.test"},"second":{"url":"https://example.test"}}}');
        $first = new McpServerCatalogEntryDTO('first', 'http', McpServerCatalogStatusEnum::CONNECTED, tools: [
            new McpToolDefinitionDTO('first_a', 'first', 'a', '', []),
            new McpToolDefinitionDTO('first_b', 'first', 'b', '', []),
        ]);
        $second = new McpServerCatalogEntryDTO('second', 'http', McpServerCatalogStatusEnum::CONNECTED, tools: [
            new McpToolDefinitionDTO('first_collision', 'second', 'peer', '', ['type' => 'object', 'properties' => new \stdClass()]),
        ]);
        $store = new SessionFileMcpToolCatalogStore($this->projectDir);
        $store->write('run', new McpToolCatalogDTO(runId: 'run', generation: 4, servers: ['first' => $first, 'second' => $second]));
        $manager = $this->createMock(McpConnectionManagerInterface::class);
        $manager->expects($this->never())->method('disconnectAll');
        $manager->expects($this->never())->method('discover');
        $manager->expects($this->once())->method('discoverServer')->willReturn(['status' => 'connected', 'transport' => 'http', 'tools' => [
            ['name' => 'b', 'inputSchema' => []],
            ['name' => 'a', 'inputSchema' => []],
            ['name' => 'collision', 'inputSchema' => []],
        ]]);

        $registry = new ToolRegistry();
        $factory = new McpToolHandlerFactory(new McpToolInvoker($manager, new StackToolExecutionContextAccessor(), McpResultMapperFixture::create($this->createStub(ToolPayloadStoreInterface::class)), $this->logger));
        $registrar = new McpToolRegistrar($store, $registry, $factory, $this->logger);
        $registrar->registerUsingCatalogFrom('run', 'run');
        $declarations = static fn (): string => json_encode(array_map(static fn ($tool) => [$tool->name, $tool->parametersJsonSchema], $registry->activeToolDefinitions()), \JSON_THROW_ON_ERROR);
        $beforeDeclarations = $declarations();
        $this->assertStringContainsString('"properties":{}', $beforeDeclarations);
        $path = $this->projectDir.'/.hatfield/sessions/run/mcp-tools.json';
        $before = json_decode((string) file_get_contents($path));
        $this->handlerWithManager($manager, $store)->onRefreshCatalog(new McpRefreshCatalogCommand('run', serverName: 'first'));
        $registrar->registerUsingCatalogFrom('run', 'run');
        $this->assertSame($beforeDeclarations, $declarations());
        $catalog = $store->read('run');
        $after = json_decode((string) file_get_contents($path));
        $this->assertSame(json_encode($before->servers), json_encode($after->servers));
        $this->assertNotNull($catalog);
        $this->assertSame(5, $catalog->generation);
        $this->assertSame(['first', 'second'], array_keys($catalog->servers));
        $this->assertSame($first->toArray(), $catalog->servers['first']->toArray());
    }

    public function testUnknownTargetRefusalDoesNotWriteOrReconnect(): void
    {
        $manager = $this->createMock(McpConnectionManagerInterface::class);
        $manager->expects($this->never())->method('disconnectAll');
        $manager->expects($this->never())->method('discover');
        $manager->expects($this->never())->method('discoverServer');
        $configPath = $this->projectDir.'/.hatfield/mcp.json';
        file_put_contents($configPath, '{"mcpServers":{"missing":{"url":"https://example.test"}}}');
        $bus = new TestMessageBus();
        (new McpSessionLifecycleDispatcher($bus, $this->logger))->dispatchRefresh('run', 'missing', 'request-1');
        file_put_contents($configPath, '{"mcpServers":{}}');
        $command = $bus->messages[0];
        $this->assertInstanceOf(McpRefreshCatalogCommand::class, $command);
        $this->handlerWithManager($manager)->onRefreshCatalog($command);
        $this->assertSame([], $this->catalogStore->writeLog);
        [$event] = iterator_to_array($this->sink->drain('run'));
        $this->assertSame(RuntimeEventTypeEnum::ModelNotification->value, $event->type);
        $this->assertSame('request-1', $event->payload['metadata']['correlation_id']);
        $this->assertSame('Unknown or disabled MCP server "missing".', $event->payload['text']);
    }

    public function testTargetRefreshWithoutCatalogDiscoversAllServers(): void
    {
        file_put_contents($this->projectDir.'/.hatfield/mcp.json', '{"mcpServers":{"first":{"url":"https://example.test"}}}');
        $manager = $this->createMock(McpConnectionManagerInterface::class);
        $manager->expects($this->never())->method('discoverServer');
        $manager->expects($this->once())->method('discover')->willReturn(['first' => ['status' => 'failed', 'transport' => 'http', 'tools' => [], 'errorMessage' => 'offline']]);

        $this->handlerWithManager($manager)->onRefreshCatalog(new McpRefreshCatalogCommand('run', serverName: 'first'));
        $this->assertSame('offline', $this->catalogStore->lastCatalog?->servers['first']->errorMessage);
        $this->assertSame(1, $this->catalogStore->lastCatalog->generation);
    }

    public function testInitializeBumpsGenerationFromExistingCatalog(): void
    {
        $this->catalogStore->write('test-run-init-gen', McpToolCatalogDTO::empty('test-run-init-gen', 7));

        $command = new McpInitializeSessionCommand(
            runId: 'test-run-init-gen',
            reason: 'start_run',
            correlationId: 'corr-init-gen',
        );

        ($this->handler)($command);

        $this->assertNotNull($this->catalogStore->lastCatalog);
        $this->assertSame(8, $this->catalogStore->lastCatalog->generation);
    }

    public function testConsumerRefusesActiveOrMissingRunBeforeTouchingClientsOrCatalog(): void
    {
        foreach ([...array_filter(RunStatus::cases(), static fn (RunStatus $status): bool => !$status->isTerminal()), null] as $status) {
            $reader = $this->createMock(RunOperationalStatusReaderInterface::class);
            $reader->expects($this->exactly(2))->method('findOperationalStatus')->with('run')->willReturn(null === $status ? null : new RunOperationalStatusDTO($status, 1));
            $manager = $this->createMock(McpConnectionManagerInterface::class);
            foreach (['disconnectAll', 'discover', 'discoverServer'] as $method) {
                $manager->expects($this->never())->method($method);
            }
            $store = $this->createMock(McpToolCatalogStoreInterface::class);
            $store->expects($this->never())->method('read');
            $store->expects($this->never())->method('write');
            $handler = $this->handlerWithManager($manager, $store, $reader);
            foreach (['first', null] as $serverName) {
                $handler->onRefreshCatalog(new McpRefreshCatalogCommand('run', correlationId: 'refused-1', serverName: $serverName));
                $events = iterator_to_array($this->sink->drain('run'));
                $this->assertCount(1, $events);
                [$event] = $events;
                $this->assertSame('mcp_refresh_refused', $event->payload['kind']);
                $this->assertSame('refused-1', $event->payload['metadata']['correlation_id']);
            }
        }
    }

    public function testTargetWriteFailureNotifiesImmediatelyWithoutRetry(): void
    {
        file_put_contents($this->projectDir.'/.hatfield/mcp.json', '{"mcpServers":{"first":{"url":"https://example.test"}}}');
        $store = $this->createMock(McpToolCatalogStoreInterface::class);
        $store->method('read')->willReturn(McpToolCatalogDTO::empty('run', 4));
        $failure = new \RuntimeException('Catalog write failed: disk unavailable');
        $store->expects($this->once())->method('write')->willThrowException($failure);
        $manager = $this->createMock(McpConnectionManagerInterface::class);
        $manager->expects($this->never())->method('disconnectAll');
        $manager->method('discoverServer')->willReturn(['status' => 'failed', 'transport' => 'http', 'tools' => []]);
        $handler = $this->handlerWithManager($manager, $store);
        $message = new McpRefreshCatalogCommand('run', correlationId: 'write-1', serverName: 'first');
        $handler->onRefreshCatalog($message);
        [$event] = iterator_to_array($this->sink->drain('run'));
        $this->assertSame('mcp_refresh_failed', $event->payload['kind']);
        $this->assertSame('write-1', $event->payload['metadata']['correlation_id']);
        $this->assertSame($failure->getMessage(), $event->payload['text']);
    }

    /**
     * A server the client gave for the session joins the configured servers of its run: validated as one of them
     * and connected after them, with the values the client gave.
     */
    public function testAServerTheClientGaveIsConnectedAfterTheConfiguredOnesAndListedWithThem(): void
    {
        file_put_contents($this->projectDir.'/.hatfield/mcp.json', json_encode(['mcpServers' => [
            'notes' => ['url' => 'https://example.test/mcp'],
        ]], \JSON_THROW_ON_ERROR));
        $manager = $this->createMock(McpConnectionManagerInterface::class);
        $discovered = [];
        $manager->expects($this->once())
            ->method('discover')
            ->willReturnCallback(static function (string $runId, ?callable $onServerDiscovered = null, array $clientServers = []) use (&$discovered): array {
                $discovered[] = [$runId, $clientServers];

                return ['notes' => self::connectedOver('http'), ...array_map(static fn (): array => self::connectedOver('stdio'), $clientServers)];
            });

        ($this->handlerWithManager($manager))(new McpInitializeSessionCommand(
            runId: 'run-with-a-client-server',
            clientServers: [[
                'name' => 'client-echo',
                'command' => \PHP_BINARY,
                'args' => ['server.php', '--quiet'],
                'env' => ['TOKEN' => 'the-clients-token'],
            ]],
        ));

        $this->assertCount(1, $discovered);
        [$runId, $clientServers] = $discovered[0];
        $this->assertSame('run-with-a-client-server', $runId);
        $server = $clientServers['client-echo'];
        $this->assertInstanceOf(McpServerDefinitionDTO::class, $server);
        $this->assertSame('client-echo', $server->name);
        $this->assertSame(McpTransportTypeEnum::STDIO, $server->transportType);
        $this->assertSame([\PHP_BINARY, ['server.php', '--quiet'], ['TOKEN' => 'the-clients-token']], [$server->command, $server->args, $server->env]);
        $servers = $this->catalogStore->lastCatalog->servers;
        $this->assertSame(['notes', 'client-echo'], array_keys($servers));
        $this->assertSame('connected', $servers['client-echo']->status->value);
    }

    #[DataProvider('serversAClientGaveThatCannotBeTaken')]
    public function testAServerTheClientGaveThatCannotBeTakenIsLoggedWithTheReasonAndLeftOut(array $server, string $reason): void
    {
        file_put_contents($this->projectDir.'/.hatfield/mcp.json', json_encode(['mcpServers' => [
            'notes' => ['url' => 'https://example.test/mcp'],
        ]], \JSON_THROW_ON_ERROR));
        $taken = null;
        $manager = $this->createMock(McpConnectionManagerInterface::class);
        $manager->expects($this->once())
            ->method('discover')
            ->willReturnCallback(static function (string $runId, ?callable $onServerDiscovered = null, array $clientServers = []) use (&$taken): array {
                $taken = $clientServers;

                return ['notes' => self::connectedOver('http')];
            });

        ($this->handlerWithManager($manager))(new McpInitializeSessionCommand(runId: 'run-untakeable', clientServers: [$server]));

        // The run keeps the servers configured for it, and is not connected to the one refused. That one is in
        // the log with the reason, as a configured server that fails is, and without the values the client sent.
        $this->assertSame([], $taken);
        $this->assertSame(['notes'], array_keys($this->catalogStore->lastCatalog->servers));
        $refused = array_values(array_filter(
            $this->logger->records,
            static fn (array $record): bool => 'warning' === $record['level']
                && 'client_server.rejected' === ($record['context']['event_type'] ?? null),
        ));
        $this->assertCount(1, $refused);
        $this->assertSame($server['name'], $refused[0]['context']['server_name']);
        $this->assertSame($reason, $refused[0]['context']['error_message']);
        $this->assertStringNotContainsString('the-clients-token', json_encode($this->logger->records, \JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function serversAClientGaveThatCannotBeTaken(): iterable
    {
        yield 'no transport at all' => [
            ['name' => 'client-broken', 'env' => ['TOKEN' => 'the-clients-token']],
            'MCP server "client-broken": missing transport. Define "command" for a STDIO server or "url" for an HTTP server.',
        ];
        yield 'the name of a configured server' => [
            ['name' => 'notes', 'command' => \PHP_BINARY, 'env' => ['TOKEN' => 'the-clients-token']],
            'MCP server "notes": a server of this name is configured for this project; the configured one is used.',
        ];
    }

    /**
     * A stdio server the client gave is started for its session alone and is gone once the MCP of that session
     * ends; one that fails on start is reported with what it said. Real fixture processes, told apart by a token
     * that nothing else in the test run carries.
     */
    public function testAServerTheClientGaveRunsForItsSessionAloneEndsWithItAndSaysHowItFailed(): void
    {
        $token = 'client-echo-'.bin2hex(random_bytes(8));
        $pathResolver = new SettingsPathResolver($this->projectDir, $this->projectDir);
        $manager = new McpConnectionManager(
            TestMcpConfigLoaderFactory::create($pathResolver, $this->projectDir),
            new McpSdkClientFactory(new McpAuthenticatorFactory(new McpCredentialStorage($pathResolver, new Filesystem()))),
            $this->logger,
        );
        $handler = $this->handlerWithManager($manager);

        try {
            $handler(new McpInitializeSessionCommand(runId: 'run-with-servers', clientServers: [
                [
                    'name' => 'client-echo',
                    'command' => \PHP_BINARY,
                    'args' => [__DIR__.'/../Fixtures/stdio-echo-server.php'],
                    'env' => ['CLIENT_ECHO_TOKEN' => $token],
                ],
                [
                    'name' => 'client-dead',
                    'command' => \PHP_BINARY,
                    'args' => ['-r', 'fwrite(STDERR, "no server here\\n"); exit(3);'],
                ],
            ]));

            $servers = $this->catalogStore->lastCatalog->servers;
            $this->assertSame(['client-echo', 'client-dead'], array_keys($servers));
            $this->assertSame('connected', $servers['client-echo']->status->value, (string) $servers['client-echo']->errorMessage);
            $this->assertContains('echo', array_column($servers['client-echo']->tools, 'mcpName'), 'The tools of the server are the session\'s');
            $this->assertSame('failed', $servers['client-dead']->status->value);
            $this->assertStringContainsString('no server here', (string) $servers['client-dead']->errorMessage);
            $this->assertStringContainsString('no server here', json_encode($this->logger->records, \JSON_THROW_ON_ERROR));
            // The shell the SDK starts a stdio server through carries the token as well as the server.
            $running = \count($this->processesStartedWith($token));
            $this->assertGreaterThan(0, $running, 'The server the client gave runs');

            // Another session of the same project, given nothing, has none of it.
            $handler(new McpInitializeSessionCommand(runId: 'run-without-servers'));
            $this->assertSame([], $this->catalogStore->lastCatalog->servers);
            $this->assertCount($running, $this->processesStartedWith($token), 'The other session started none of it');

            // The session that was given the server ends.
            $handler->onDisconnectSession(new McpDisconnectSessionCommand('run-with-servers'));
            $this->awaitNoProcessWith($token);
        } finally {
            $manager->disconnectAll('run-with-servers');
        }
    }

    /** @return array{status: string, transport: string, tools: list<array<string, mixed>>} */
    private static function connectedOver(string $transport): array
    {
        return ['status' => 'connected', 'transport' => $transport, 'tools' => []];
    }

    /**
     * The processes started with the token in their environment, which is how a server this test asked for is told
     * from every other: this process did not get it.
     *
     * @return list<int>
     */
    private function processesStartedWith(string $token): array
    {
        $pids = [];
        foreach (glob('/proc/[0-9]*') ?: [] as $process) {
            $environ = @file_get_contents($process.'/environ');
            if (false !== $environ && str_contains($environ, 'CLIENT_ECHO_TOKEN='.$token)) {
                $pids[] = (int) basename($process);
            }
        }

        return $pids;
    }

    /**
     * Waits for what the disconnect set ending to be gone. The SDK terminates and reaps the shell it started a
     * stdio server through; the server under it ends once it reads the end of its input, which is not
     * synchronous with the disconnect.
     */
    private function awaitNoProcessWith(string $token): void
    {
        $deadline = hrtime(true) + 2_000_000_000;
        while ([] !== $this->processesStartedWith($token) && hrtime(true) < $deadline) {
            \Amp\delay(0.01);
        }
        $this->assertSame([], $this->processesStartedWith($token), 'The server ended with the session');
    }

    private function handlerWithManager(McpConnectionManagerInterface $manager, ?McpToolCatalogStoreInterface $store = null, ?RunOperationalStatusReaderInterface $reader = null): McpInitializeSessionHandler
    {
        return new McpInitializeSessionHandler(
            TestMcpConfigLoaderFactory::create(new SettingsPathResolver($this->projectDir, $this->projectDir), $this->projectDir),
            $manager,
            $store ?? $this->catalogStore,
            $this->logger,
            new McpToolCatalogBuilder($this->logger),
            $this->sink,
            new StdoutRuntimeEventSink(),
            new Serializer([new ObjectNormalizer()]),
            $reader ?? $this->idleStatusReader(),
        );
    }

    private function idleStatusReader(): RunOperationalStatusReaderInterface
    {
        $reader = $this->createStub(RunOperationalStatusReaderInterface::class);
        $reader->method('findOperationalStatus')->willReturn(new RunOperationalStatusDTO(RunStatus::Completed, 1));

        return $reader;
    }
}

/**
 * Test double for McpToolCatalogStoreInterface that records writes.
 */
final class TestMcpCatalogStore implements McpToolCatalogStoreInterface
{
    public bool $wasWritten = false;
    public string $lastRunId = '';
    public ?McpToolCatalogDTO $lastCatalog = null;
    public array $reads = [];

    /**
     * All writes in order, each entry: ['runId' => string, 'catalog' => McpToolCatalogDTO].
     *
     * @var list<array{runId: string, catalog: McpToolCatalogDTO}>
     */
    public array $writeLog = [];

    public function write(string $runId, McpToolCatalogDTO $catalog): void
    {
        $this->wasWritten = true;
        $this->lastRunId = $runId;
        $this->lastCatalog = $catalog;
        $this->reads[$runId] = $catalog;
        $this->writeLog[] = ['runId' => $runId, 'catalog' => $catalog];
    }

    public function read(string $runId): ?McpToolCatalogDTO
    {
        return $this->reads[$runId] ?? null;
    }
}
