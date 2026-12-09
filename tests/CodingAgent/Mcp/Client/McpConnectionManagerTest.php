<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Tests\Mcp\Client;

use Ineersa\AgentCore\Application\Tool\StackToolExecutionContextAccessor;
use Ineersa\AgentCore\Application\Tool\ToolContext;
use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Hook\NullCancellationToken;
use Ineersa\AgentCore\Contract\Tool\ToolCallException;
use Ineersa\AgentCore\Contract\Tool\ToolPayloadStoreInterface;
use Ineersa\AgentCore\Tests\Support\TestLogger;
use Ineersa\CodingAgent\Config\SettingsPathResolver;
use Ineersa\CodingAgent\Mcp\Auth\McpAuthenticatorFactory;
use Ineersa\CodingAgent\Mcp\Auth\McpCredentialStorage;
use Ineersa\CodingAgent\Mcp\Client\McpClientConnectionException;
use Ineersa\CodingAgent\Mcp\Client\McpClientInterruptedException;
use Ineersa\CodingAgent\Mcp\Client\McpClientInvocationException;
use Ineersa\CodingAgent\Mcp\Client\McpConnectionManager;
use Ineersa\CodingAgent\Mcp\Client\McpConnectionManagerInterface;
use Ineersa\CodingAgent\Mcp\Client\McpSdkClientFactory;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Exception\McpInteractionRequiredException;
use Ineersa\CodingAgent\Mcp\Tool\McpToolInvoker;
use Ineersa\CodingAgent\Tests\Support\Mcp\McpHttpFixture;
use Ineersa\CodingAgent\Tests\Support\Mcp\TestMcpConfigLoaderFactory;
use Ineersa\CodingAgent\Tests\Support\McpResultMapperFixture;
use Ineersa\CodingAgent\Tests\Support\TestDirectoryIsolation;
use Mcp\Client\Auth\AccessToken;
use Mcp\Client\Exception\AuthorizationException;
use Mcp\Client\Exception\ConnectionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Test thesis 1: McpConnectionManager can connect to a STDIO fixture MCP
 * server and discover tools (listTools) through McpClientInterface.
 *
 * Test thesis 2: McpConnectionManager can connect to an HTTP fixture MCP
 * server (PHP built-in + Streamable HTTP) and discover tools.
 *
 * Test thesis 3: Discovery returns connected status with correct tool count
 * and tools have name/description/inputSchema keys.
 *
 * Test thesis 4: Failed server discovery is recorded with failed status,
 * diagnostic-safe error message, and no tools — never crashes the session.
 *
 * Test thesis 5: disconnectAll closes broker-owned clients for a run
 * without throwing.
 *
 * Test thesis 6: Error message sanitization redacts secret-bearing substrings
 * (bearer tokens, authorization headers, api_key, password, token values)
 * from log messages while preserving the class of error.
 *
 * Test thesis 7: Callback failure after successful server discovery must not
 * corrupt the discovery result (connected stays connected, discover() does
 * not throw, and callback failure is logged with correct attribution).
 *
 * Test thesis 8: Callback failure after failed server discovery must not
 * propagate (discover() returns failed result, does not throw).
 *
 * Test thesis 9: Callback is invoked once per server result with cumulative
 * results.
 */
class McpConnectionManagerTest extends TestCase
{
    private string $projectDir;
    private string $fixturePath;
    private McpConnectionManagerInterface $manager;
    private TestLogger $logger;

    protected function setUp(): void
    {
        $this->projectDir = TestDirectoryIsolation::createProjectTempDir('mcp-conn-mgr');
        TestDirectoryIsolation::createHatfieldTree($this->projectDir);

        // Fixture server path relative to worktree root
        $this->fixturePath = __DIR__.'/../Fixtures/stdio-echo-server.php';

        $pathResolver = new SettingsPathResolver(
            appRoot: $this->projectDir,
            homeDir: $this->projectDir,
        );

        $configLoader = TestMcpConfigLoaderFactory::create($pathResolver, $this->projectDir);

        $this->logger = new TestLogger();
        $this->manager = new McpConnectionManager(
            $configLoader,
            new McpSdkClientFactory(new McpAuthenticatorFactory(new McpCredentialStorage($pathResolver, new Filesystem()))),
            $this->logger,
        );
    }

    protected function tearDown(): void
    {
        // Disconnect all clients to clean up any lingering processes
        try {
            $this->manager->disconnectAll('test-run');
            $this->manager->disconnectAll('test-run-fail');
            $this->manager->disconnectAll('test-run-empty');
            $this->manager->disconnectAll('test-run-http');
            $this->manager->disconnectAll('test-run-http-session');
        } catch (\Throwable) {
            // Best-effort cleanup
        }

        TestDirectoryIsolation::removeDirectory($this->projectDir);
    }

    public function testDiscoverStdioServerReturnsConnectedWithTools(): void
    {
        // Write an mcp.json with the fixture STDIO server
        $mcpConfig = [
            'mcpServers' => [
                'fixture' => [
                    'command' => \PHP_BINARY,
                    'args' => [$this->fixturePath],
                    'timeoutMs' => 10000,
                    'startupTimeoutMs' => 10000,
                ],
            ],
        ];
        file_put_contents(
            $this->projectDir.'/.hatfield/mcp.json',
            json_encode($mcpConfig, \JSON_PRETTY_PRINT),
        );

        $results = $this->manager->discover('test-run');

        $this->assertArrayHasKey('fixture', $results, 'Fixture server should appear in discovery results');
        $this->assertSame('connected', $results['fixture']['status'], 'Fixture server should connect successfully');
        $this->assertSame('stdio', $results['fixture']['transport']);

        $tools = $results['fixture']['tools'];
        $this->assertGreaterThanOrEqual(2, \count($tools), 'Should discover at least 2 tools (echo, reverse)');

        // Find the echo tool
        $echoTool = $this->findTool($tools, 'echo');
        $this->assertNotNull($echoTool, 'Should discover echo tool');
        $this->assertArrayHasKey('description', $echoTool);
        $this->assertArrayHasKey('inputSchema', $echoTool);
        $this->assertIsArray($echoTool['inputSchema']);
        $this->assertSame('object', $echoTool['inputSchema']['type'] ?? '');

        // Find the reverse tool
        $reverseTool = $this->findTool($tools, 'reverse');
        $this->assertNotNull($reverseTool, 'Should discover reverse tool');

        // Verify structured logs
        $infoLogs = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'info' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'discovery.server_connected',
        ));
        $this->assertCount(1, $infoLogs);
        $this->assertSame('fixture', $infoLogs[0]['context']['server_name']);

        // Verify starting log exists before connect
        $startingLogs = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'info' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'discovery.server_starting',
        ));
        $this->assertCount(1, $startingLogs);
        $this->assertSame('fixture', $startingLogs[0]['context']['server_name']);
        $this->assertSame('stdio', $startingLogs[0]['context']['transport']);

        // Cleanup
        $this->manager->disconnectAll('test-run');
    }

    public function testConnectionFailureDuringToolCallPreservesSdkCause(): void
    {
        $port = $this->findAvailablePort();
        $this->assertNotNull($port, 'No available port found for failed-HTTP test');

        file_put_contents($this->projectDir.'/.hatfield/mcp.json', json_encode([
            'mcpServers' => ['fixture' => ['url' => \sprintf('http://127.0.0.1:%d/mcp', $port), 'headers' => ['Authorization' => 'fixture-static']]],
        ], \JSON_THROW_ON_ERROR));

        try {
            $this->manager->callTool('test-run', 'fixture', 'echo');
            $this->fail('Expected the connection exception to propagate.');
        } catch (McpClientConnectionException $error) {
            $this->assertInstanceOf(ConnectionException::class, $error->getPrevious());
            $this->assertSame($error->getPrevious()->getMessage(), $error->getMessage());
        }
    }

    public function testCancelledStdioCallLeavesConnectionUsable(): void
    {
        $marker = $this->projectDir.'/cancel-marker';
        file_put_contents($marker, '');
        file_put_contents($this->projectDir.'/.hatfield/mcp.json', json_encode([
            'mcpServers' => [
                'fixture' => [
                    'command' => \PHP_BINARY,
                    'args' => [__DIR__.'/../Fixtures/stdio-cancellation-server.php'],
                    'env' => ['MCP_FIXTURE_MARKER' => $marker],
                    'timeoutMs' => 5000,
                ],
            ],
        ], \JSON_THROW_ON_ERROR));

        $this->assertSame('connected', $this->manager->discover('test-run')['fixture']['status']);
        $token = new class($marker) implements CancellationTokenInterface {
            public function __construct(private readonly string $marker)
            {
            }

            public function isCancellationRequested(): bool
            {
                return 'received' === file_get_contents($this->marker);
            }
        };

        try {
            $this->manager->callTool('test-run', 'fixture', 'slow', cancellationToken: $token);
            $this->fail('The pending MCP call must stop when its token is cancelled.');
        } catch (McpClientInterruptedException $e) {
            $this->assertSame('The client cancelled the request.', $e->getMessage());
        }

        $this->assertSame('quick', $this->manager->callTool('test-run', 'fixture', 'fast')['content'][0]['text']);
        $this->assertMatchesRegularExpression('/^cancelled:\\d+$/', file_get_contents($marker));
    }

    public function testExpiredStdioDeadlineLeavesConnectionUsable(): void
    {
        $marker = $this->projectDir.'/deadline-marker';
        file_put_contents($marker, '');
        file_put_contents($this->projectDir.'/.hatfield/mcp.json', json_encode([
            'mcpServers' => [
                'fixture' => [
                    'command' => \PHP_BINARY,
                    'args' => [__DIR__.'/../Fixtures/stdio-cancellation-server.php'],
                    'env' => ['MCP_FIXTURE_MARKER' => $marker],
                    'timeoutMs' => 50,
                ],
            ],
        ], \JSON_THROW_ON_ERROR));

        $this->assertSame('connected', $this->manager->discover('test-run')['fixture']['status']);

        try {
            $this->manager->callTool('test-run', 'fixture', 'slow');
            $this->fail('An expired MCP deadline must interrupt the pending call.');
        } catch (McpClientInterruptedException $e) {
            $this->assertSame('The request deadline expired.', $e->getMessage());
        }

        $this->assertSame('quick', $this->manager->callTool('test-run', 'fixture', 'fast')['content'][0]['text']);
        $this->assertMatchesRegularExpression('/^cancelled:\\d+$/', file_get_contents($marker));
    }

    public function testFailedTargetDiscoveryPreservesOtherClientAndReportsStderr(): void
    {
        $healthy = new McpServerDefinitionDTO('healthy', command: \PHP_BINARY, args: [$this->fixturePath]);
        $target = new McpServerDefinitionDTO('target', command: \PHP_BINARY, args: [$this->fixturePath]);
        $this->assertSame('connected', $this->manager->discoverServer('test-run', $healthy)['status']);
        $this->assertSame('connected', $this->manager->discoverServer('test-run', $target)['status']);

        $result = $this->manager->discoverServer('test-run', new McpServerDefinitionDTO(
            'target',
            command: \PHP_BINARY,
            args: ['-r', 'fgets(STDIN); fwrite(STDERR, "fixture initialization failed code:127 https://example.test/help?ref=stdio"); exit(1);'],
        ));

        $this->assertSame('failed', $result['status']);
        $this->assertStringContainsString('fixture initialization failed code:127 https://example.test/help?ref=stdio', $result['errorMessage'] ?? '');
        $this->assertSame('echo: ok', $this->manager->callTool('test-run', 'healthy', 'echo', ['text' => 'ok'])['content'][0]['text']);
        $disconnects = array_values(array_filter($this->logger->records, static fn (array $r): bool => ($r['context']['event_type'] ?? '') === 'server.disconnected'));
        $this->assertCount(1, $disconnects);
        $this->assertSame('target', $disconnects[0]['context']['server_name']);
    }

    public function testAServerAClientGaveIsConnectedAgainForALaterCallOfItsRunAndOfAChildRun(): void
    {
        // No file holds this server: it was given with the run.
        $server = new McpServerDefinitionDTO('client', command: \PHP_BINARY, args: [$this->fixturePath]);

        try {
            $this->assertSame('connected', $this->manager->discover('test-run', null, ['client' => $server])['client']['status']);
            $this->assertSame('echo: first', $this->manager->callTool('test-run', 'client', 'echo', ['text' => 'first'])['content'][0]['text']);

            // A call the server cannot answer ends its connection, as every failed call does.
            $failure = null;
            try {
                $this->manager->callTool('test-run', 'client', 'no-such-tool');
            } catch (\Throwable $failure) {
            }
            $this->assertNotNull($failure, 'A call to a tool the server does not have fails');
            $this->assertNotInstanceOf(McpClientInterruptedException::class, $failure);

            $this->assertSame('echo: again', $this->manager->callTool('test-run', 'client', 'echo', ['text' => 'again'])['content'][0]['text']);
            // The tools a child run calls are those its parent was given.
            $this->assertSame('echo: child', $this->manager->callTool('test-run-child', 'client', 'echo', ['text' => 'child'])['content'][0]['text']);

            // Once its run is disconnected the server is gone for good: no file holds it to bring it back from.
            $this->manager->disconnectAll('test-run');
            $late = null;
            try {
                $this->manager->callTool('test-run', 'client', 'echo', ['text' => 'late']);
            } catch (McpClientInvocationException $late) {
            }
            $this->assertSame('MCP server "client" is not connected after reconnect attempt.', $late?->getMessage());
        } finally {
            $this->manager->disconnectAll('test-run');
            $this->manager->disconnectAll('test-run-child');
        }
    }

    public function testDiscoverFailedServerReturnsFailedStatus(): void
    {
        // Use an unused TCP port on localhost for an HTTP connection that
        // will fail cleanly with a ConnectionException (connection refused).
        // Avoids verndor STDIO broken-pipe PHP notices triggered by
        // nonexistent-command process launch.
        $port = $this->findAvailablePort();
        $this->assertNotNull($port, 'No available port found for failed-HTTP test');

        // Write an mcp.json with an HTTP server pointing at an unused port
        $mcpConfig = [
            'mcpServers' => [
                'broken' => [
                    'url' => \sprintf('http://127.0.0.1:%d/mcp', $port),
                    'timeoutMs' => 2000,
                    'startupTimeoutMs' => 2000,
                ],
            ],
        ];
        file_put_contents(
            $this->projectDir.'/.hatfield/mcp.json',
            json_encode($mcpConfig, \JSON_PRETTY_PRINT),
        );

        $results = $this->manager->discover('test-run-fail');

        $this->assertArrayHasKey('broken', $results);
        $this->assertSame('failed', $results['broken']['status']);
        $this->assertSame('http', $results['broken']['transport']);
        $this->assertArrayHasKey('errorMessage', $results['broken']);
        $this->assertCount(0, $results['broken']['tools'], 'Failed server should have no tools');

        // Verify warning log exists for the failed server
        $warnings = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'warning' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'discovery.server_failed',
        ));
        $this->assertCount(1, $warnings);
        $this->assertSame('broken', $warnings[0]['context']['server_name']);
        $this->assertSame('http', $warnings[0]['context']['transport']);

        // Verify starting log exists per server before connect attempt
        $startingLogs = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'info' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'discovery.server_starting',
        ));
        $this->assertCount(1, $startingLogs);
        $this->assertSame('broken', $startingLogs[0]['context']['server_name']);
        $this->assertSame('http', $startingLogs[0]['context']['transport']);
        $this->assertSame('test-run-fail', $startingLogs[0]['context']['run_id']);
    }

    public function testDiscoverWithEmptyConfigReturnsEmptyResults(): void
    {
        // No mcp.json — empty config
        $results = $this->manager->discover('test-run-empty');

        $this->assertIsArray($results);
        $this->assertCount(0, $results, 'Empty config should produce no discovery results');
    }

    public function testDisconnectAllCleansUpClients(): void
    {
        // First connect
        $mcpConfig = [
            'mcpServers' => [
                'fixture' => [
                    'command' => \PHP_BINARY,
                    'args' => [$this->fixturePath],
                    'timeoutMs' => 10000,
                    'startupTimeoutMs' => 10000,
                ],
            ],
        ];
        file_put_contents(
            $this->projectDir.'/.hatfield/mcp.json',
            json_encode($mcpConfig, \JSON_PRETTY_PRINT),
        );

        $this->manager->discover('test-run');

        // Disconnect should not throw; rediscovery after cleanup should reconnect.
        $this->manager->disconnectAll('test-run');

        $results = $this->manager->discover('test-run');
        $this->assertArrayHasKey('fixture', $results);
        $this->assertSame('connected', $results['fixture']['status']);
    }

    public function testDiscoverHttpServerReturnsConnectedWithTools(): void
    {
        McpHttpFixture::run(function (string $host, int $port, $stderr): void {
            // Write an mcp.json with the HTTP server
            $mcpConfig = [
                'mcpServers' => [
                    'http-fixture' => [
                        'url' => \sprintf('http://%s:%d/mcp', $host, $port),
                        'timeoutMs' => 10000,
                    ],
                ],
            ];
            file_put_contents(
                $this->projectDir.'/.hatfield/mcp.json',
                json_encode($mcpConfig, \JSON_PRETTY_PRINT),
            );

            $results = $this->manager->discover('test-run-http');

            $this->assertArrayHasKey('http-fixture', $results, 'HTTP fixture server should appear in discovery results');
            $this->assertSame('connected', $results['http-fixture']['status'], 'HTTP fixture server should connect successfully');
            $this->assertSame('http', $results['http-fixture']['transport']);

            $tools = $results['http-fixture']['tools'];
            $this->assertGreaterThanOrEqual(2, \count($tools), 'Should discover at least 2 tools (hello, add)');

            // Find the hello tool
            $helloTool = $this->findTool($tools, 'hello');
            $this->assertNotNull($helloTool, 'Should discover hello tool');
            $this->assertArrayHasKey('description', $helloTool);
            $this->assertArrayHasKey('inputSchema', $helloTool);

            // Find the add tool
            $addTool = $this->findTool($tools, 'add');
            $this->assertNotNull($addTool, 'Should discover add tool');

            // Exercise the SDK's PSR-18 HTTP transport beyond the discovery handshake.
            $result = $this->manager->callTool('test-run-http', 'http-fixture', 'hello', ['name' => 'Ada'], new NullCancellationToken(), 2);
            $this->assertSame('Hello, Ada', $result['content'][0]['text']);
            $accessor = new StackToolExecutionContextAccessor();
            $invoker = new McpToolInvoker($this->manager, $accessor, McpResultMapperFixture::create($this->createStub(ToolPayloadStoreInterface::class)), new TestLogger());
            try {
                $accessor->with(new ToolContext('test-run-http', 1, 'call', 'fixture_add', new NullCancellationToken(), null), static fn () => $invoker->invoke('http-fixture', 'add', []));
                $this->fail('Expected a semantic SDK request error.');
            } catch (ToolCallException $e) {
                $this->assertFalse($e->retryable());
                $this->assertStringContainsString('Invalid params: add expects integers', $e->getMessage());
                $this->assertSame(-32602, $e->getPrevious()?->getCode());
            }

            // Verify structured logs — transport should be http
            $infoLogs = array_values(array_filter(
                $this->logger->records,
                static fn (array $r): bool => 'info' === $r['level']
                    && ($r['context']['mcp_event'] ?? '') === 'discovery.server_connected',
            ));
            $this->assertCount(1, $infoLogs);
            $this->assertSame('http-fixture', $infoLogs[0]['context']['server_name']);
            $this->assertSame('http', $infoLogs[0]['context']['transport']);

            // Starting log must also be present
            $startingLogs = array_values(array_filter(
                $this->logger->records,
                static fn (array $r): bool => 'info' === $r['level']
                    && ($r['context']['mcp_event'] ?? '') === 'discovery.server_starting',
            ));
            $this->assertCount(1, $startingLogs);
            $this->assertSame('http-fixture', $startingLogs[0]['context']['server_name']);

            $origin = 'http://'.$host.':'.$port;
            $remote = $origin.'/oauth';
            stream_set_blocking($stderr, false);
            file_put_contents($this->projectDir.'/.hatfield/mcp.json', json_encode(['mcpServers' => [
                'oauth' => ['url' => $remote, 'oauth' => ['clientId' => 'app', 'issuer' => $origin]],
                'forbidden' => ['url' => $origin.'/forbidden'],
                'step-up' => ['url' => $origin.'/step-up'],
                'static' => ['url' => $remote, 'headers' => ['aUtHoRiZaTiOn' => 'Bearer stored-access']],
                'peer' => ['url' => $origin.'/mcp', 'oauth' => ['clientId' => 'fixture', 'clientSecret' => 'docs', 'issuer' => $origin]],
            ]], \JSON_THROW_ON_ERROR));
            $results = $this->manager->discover('test-run-http');
            $this->assertSame('needs_auth', $results['oauth']['status']);
            $this->assertStringContainsString('hatfield mcp:auth oauth', $results['oauth']['errorMessage']);
            $this->assertStringContainsString('HTTP 401', $results['oauth']['errorMessage']);
            $this->assertSame('needs_auth', $results['step-up']['status']);
            $this->assertStringContainsString('HTTP 403 insufficient_scope', $results['step-up']['errorMessage']);
            $this->assertSame('failed', $results['forbidden']['status']);
            $this->assertStringContainsString('access_denied', $results['forbidden']['errorMessage']);
            $this->assertStringContainsString('denied', $results['forbidden']['errorMessage']);
            foreach (['fixture-code', 'fixture-secret', 'fixture-token', 'fixture-state'] as $secret) {
                $this->assertStringNotContainsString($secret, $results['forbidden']['errorMessage']);
                $this->assertStringNotContainsString($secret, json_encode($this->logger->records, \JSON_THROW_ON_ERROR));
            }
            $this->assertStringContainsString('403', $results['forbidden']['errorMessage']);
            $this->assertSame('connected', $results['static']['status']);
            $this->assertSame('connected', $results['peer']['status']);
            $this->assertStringContainsString('https://github.com/o/r/issues?state=open&code=example&error_description=docs', $results['peer']['tools'][0]['description']);
            $this->assertStringNotContainsString('oauth-fixture:', stream_get_contents($stderr));

            $paths = new SettingsPathResolver(appRoot: $this->projectDir, homeDir: $this->projectDir);
            $storage = new McpCredentialStorage($paths, new Filesystem());
            $loader = TestMcpConfigLoaderFactory::create($paths, $this->projectDir);
            $definition = $loader->load()->servers['oauth'];
            $sdkStorage = $storage->forServer($definition);
            $sdkStorage->saveToken($origin, $remote.'#authorization_code app', new AccessToken('stored-access', clientId: 'app'));
            $this->assertSame('connected', $this->manager->discoverServer('test-run-http', $definition)['status']);
            $toolError = $this->manager->callTool('test-run-http', 'oauth', 'hello', ['name' => 'echo-error']);
            $this->assertTrue($toolError['isError']);
            $this->assertSame('Provider rejected <redacted> https://issuer.test/authorize?<redacted>', $toolError['content'][0]['text']);
            $storage->remove($definition);
            try {
                $this->manager->callTool('test-run-http', 'oauth', 'add');
                $this->fail('A live session challenged after logout must require interaction.');
            } catch (McpInteractionRequiredException $e) {
                $this->assertStringContainsString('Provider rejected <redacted>', $e->getMessage());
                $this->assertStringNotContainsString('stored-access', $e->getMessage());
            }
            foreach ([
                ['stored-access', time() + 3600, null, 'connected'],
                ['expired-access', time() - 10, 'accepted-refresh', 'connected'],
                ['expired-access', time() - 10, 'revoked-refresh', 'needs_auth'],
            ] as [$access, $expires, $refresh, $status]) {
                $sdkStorage->saveToken($origin, $remote.'#authorization_code app', new AccessToken($access, 'Bearer', $expires, $refresh, [], 'app'));
                $this->assertSame($status, $this->manager->discoverServer('test-run-http', $definition)['status']);
            }
            $requests = stream_get_contents($stderr);
            $this->assertSame(2, substr_count($requests, 'oauth-fixture: /token'));
            $this->assertStringNotContainsString('oauth-fixture: /register', $requests);
            $sdkStorage->saveToken($origin, $remote.'#authorization_code app', new AccessToken('fixture-echo-access', clientId: 'app'));
            try {
                $this->manager->callTool('test-run-http', 'oauth', 'hello');
                $this->fail('Reconnect must surface the real authorization failure.');
            } catch (AuthorizationException $e) {
                $this->assertStringContainsString('blocked <redacted>', $e->getMessage());
                $this->assertStringNotContainsString('fixture-echo-access', $e->getMessage());
                $this->assertNull($e->getPrevious());
            }
            try {
                $accessor->with(new ToolContext('test-run-http', 1, 'forbidden-call', 'fixture_hello', new NullCancellationToken(), null), static fn () => $invoker->invoke('forbidden', 'hello', []));
                $this->fail('Expected a nonretryable authorization refusal.');
            } catch (ToolCallException $e) {
                $this->assertFalse($e->retryable());
                $this->assertStringContainsString('access_denied', $e->getMessage());
            }
            $sdkStorage->saveToken($origin, $remote.'#authorization_code app', new AccessToken('fixture-metadata-secret', clientId: 'app'));
            $metadata = $this->manager->discoverServer('test-run-http', $definition);
            $this->assertSame('failed', $metadata['status']);
            $this->assertSame([], $metadata['tools']);
            $this->assertStringNotContainsString('fixture-metadata-secret', json_encode($this->logger->records, \JSON_THROW_ON_ERROR));
            $this->assertStringContainsString('oauth-fixture: session deleted', stream_get_contents($stderr));
            $storage->remove($definition);
            $this->assertFalse($storage->exists($definition));
            $this->assertSame('needs_auth', $this->manager->discoverServer('test-run-http', $definition)['status']);

            // Cleanup client
            $this->manager->disconnectAll('test-run-http');
        });
    }

    /** @return iterable<string, array{string, string}> */
    public static function expiredHttpSessionBodyProvider(): iterable
    {
        yield 'empty body' => ['', ''];
        yield 'plain text body' => ['text/plain', 'Session expired'];
    }

    #[DataProvider('expiredHttpSessionBodyProvider')]
    public function testExpiredHttpSessionReconnectsWithoutOldSessionId(string $contentType, string $body): void
    {
        $port = $this->findAvailablePort();
        $this->assertNotNull($port, 'No available port found for HTTP fixture');

        $stateFile = $this->projectDir.'/http-session-state';
        $invalidateFile = $this->projectDir.'/http-session-invalidate';
        $headerLog = $this->projectDir.'/http-session-headers.jsonl';
        file_put_contents($stateFile, '');
        file_put_contents($headerLog, '');

        $fixtureScript = __DIR__.'/../Fixtures/http-stateful-session-server.php';
        $host = '127.0.0.1';
        $process = proc_open(
            [\PHP_BINARY, '-S', $host.':'.$port, $fixtureScript],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            null,
            [
                'MCP_FIXTURE_STATE' => $stateFile,
                'MCP_FIXTURE_INVALIDATE' => $invalidateFile,
                'MCP_FIXTURE_HEADER_LOG' => $headerLog,
                'MCP_FIXTURE_404_CONTENT_TYPE' => $contentType,
                'MCP_FIXTURE_404_BODY' => $body,
            ],
        );
        $this->assertIsResource($process, 'Failed to start stateful HTTP fixture server');

        $cleanup = static function () use ($process, $pipes): void {
            foreach ($pipes as $pipe) {
                if (\is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
            if (\is_resource($process)) {
                @proc_terminate($process, \SIGTERM);
                @proc_close($process);
            }
        };

        try {
            $ready = false;
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $stderr = stream_get_contents($pipes[2]) ?: '';
                    $this->fail('Stateful HTTP fixture exited before listen readiness: '.$stderr);
                }
                $socket = @stream_socket_client(\sprintf('tcp://%s:%d', $host, $port), $errno, $errstr, 0.05);
                if (false !== $socket) {
                    fclose($socket);
                    $ready = true;
                    break;
                }
                usleep(5_000);
            }
            $this->assertTrue($ready, 'Stateful HTTP fixture did not accept TCP connections within 5s');

            file_put_contents(
                $this->projectDir.'/.hatfield/mcp.json',
                json_encode([
                    'mcpServers' => [
                        'http-session' => [
                            'url' => \sprintf('http://%s:%d/mcp', $host, $port),
                            'timeoutMs' => 1000,
                        ],
                    ],
                ], \JSON_THROW_ON_ERROR),
            );

            $results = $this->manager->discover('test-run-http-session');
            $this->assertSame('connected', $results['http-session']['status']);

            $firstSession = trim((string) file_get_contents($stateFile));
            $this->assertNotSame('', $firstSession);

            $hello = $this->manager->callTool(
                'test-run-http-session',
                'http-session',
                'hello',
                ['name' => 'Ada'],
                new NullCancellationToken(),
                1,
            );
            $this->assertSame('Hello, Ada', $hello['content'][0]['text']);

            file_put_contents($invalidateFile, '1');

            try {
                $this->manager->callTool(
                    'test-run-http-session',
                    'http-session',
                    'hello',
                    ['name' => 'expired'],
                    new NullCancellationToken(),
                    1,
                );
                $this->fail('An expired HTTP session must surface as a connection failure.');
            } catch (McpClientInterruptedException $e) {
                $this->fail('Expired HTTP sessions must not be preserved as interruptions: '.$e->getMessage());
            } catch (McpClientInvocationException $e) {
                $this->assertSame('The HTTP session has expired.', $e->getMessage());
                $this->assertSame(404, $e->getCode());
            }

            $recovered = $this->manager->callTool(
                'test-run-http-session',
                'http-session',
                'hello',
                ['name' => 'Bob'],
                new NullCancellationToken(),
                1,
            );
            $this->assertSame('Hello, Bob', $recovered['content'][0]['text']);

            $secondSession = trim((string) file_get_contents($stateFile));
            $this->assertNotSame('', $secondSession);
            $this->assertNotSame($firstSession, $secondSession);

            $entries = array_values(array_filter(array_map(
                static function (string $line): ?array {
                    $line = trim($line);
                    if ('' === $line) {
                        return null;
                    }

                    /** @var array{method: string, session: string, status: int, response_session: ?string} $decoded */
                    $decoded = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);

                    return $decoded;
                },
                explode("\n", (string) file_get_contents($headerLog)),
            )));

            $expiredCall = null;
            $freshInitialize = null;
            foreach ($entries as $entry) {
                if ('tools/call' === $entry['method'] && $firstSession === $entry['session'] && 404 === $entry['status']) {
                    $expiredCall = $entry;
                }
                if ('initialize' === $entry['method'] && '' === $entry['session'] && 200 === $entry['status'] && $secondSession === ($entry['response_session'] ?? null)) {
                    $freshInitialize = $entry;
                }
            }

            $this->assertNotNull($expiredCall, 'The expired call must send the old session id and receive HTTP 404.');
            $this->assertNotNull($freshInitialize, 'Recovery must initialize a new session without the old id.');

            $this->manager->disconnectAll('test-run-http-session');
        } finally {
            $cleanup();
        }
    }

    public function testCancellationNotificationExpiryReconnectsWithoutOldSessionId(): void
    {
        $port = $this->findAvailablePort();
        $this->assertNotNull($port, 'No available port found for HTTP fixture');

        $stateFile = $this->projectDir.'/http-cancel-session-state';
        $headerLog = $this->projectDir.'/http-cancel-session-headers.jsonl';
        $receivedFile = $this->projectDir.'/http-cancel-session-received';
        file_put_contents($stateFile, '');
        file_put_contents($headerLog, '');
        file_put_contents($receivedFile, '');

        $fixtureScript = __DIR__.'/../Fixtures/http-stateful-session-server.php';
        $host = '127.0.0.1';
        $env = [
            'MCP_FIXTURE_STATE' => $stateFile,
            'MCP_FIXTURE_HEADER_LOG' => $headerLog,
            'MCP_FIXTURE_RECEIVED' => $receivedFile,
            'MCP_FIXTURE_EXPIRE_ON_CANCEL' => '1',
            'MCP_FIXTURE_404_CONTENT_TYPE' => 'text/plain',
            'MCP_FIXTURE_404_BODY' => 'Session expired',
        ];

        $process = proc_open(
            [\PHP_BINARY, '-S', $host.':'.$port, $fixtureScript],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            null,
            $env,
        );
        $this->assertIsResource($process, 'Failed to start stateful HTTP fixture server');

        $cleanup = static function () use ($process, $pipes): void {
            foreach ($pipes as $pipe) {
                if (\is_resource($pipe)) {
                    @fclose($pipe);
                }
            }
            if (\is_resource($process)) {
                @proc_terminate($process, \SIGTERM);
                @proc_close($process);
            }
        };

        try {
            $ready = false;
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $stderr = stream_get_contents($pipes[2]) ?: '';
                    $this->fail('Stateful HTTP fixture exited before listen readiness: '.$stderr);
                }
                $socket = @stream_socket_client(\sprintf('tcp://%s:%d', $host, $port), $errno, $errstr, 0.05);
                if (false !== $socket) {
                    fclose($socket);
                    $ready = true;
                    break;
                }
                usleep(5_000);
            }
            $this->assertTrue($ready, 'Stateful HTTP fixture did not accept TCP connections within 5s');

            file_put_contents(
                $this->projectDir.'/.hatfield/mcp.json',
                json_encode([
                    'mcpServers' => [
                        'http-session' => [
                            'url' => \sprintf('http://%s:%d/mcp', $host, $port),
                            'timeoutMs' => 1000,
                        ],
                    ],
                ], \JSON_THROW_ON_ERROR),
            );

            $results = $this->manager->discover('test-run-http-session');
            $this->assertSame('connected', $results['http-session']['status']);

            $firstSession = trim((string) file_get_contents($stateFile));
            $this->assertNotSame('', $firstSession);

            $token = new class($receivedFile) implements CancellationTokenInterface {
                public function __construct(private readonly string $marker)
                {
                }

                public function isCancellationRequested(): bool
                {
                    return 'received' === file_get_contents($this->marker);
                }
            };

            try {
                $this->manager->callTool(
                    'test-run-http-session',
                    'http-session',
                    'slow',
                    [],
                    $token,
                );
                $this->fail('Cancellation that expires the HTTP session must interrupt the pending call.');
            } catch (McpClientInterruptedException $e) {
                $this->assertSame(
                    'The client cancelled the request.',
                    $e->getMessage(),
                );
            }

            $entries = array_values(array_filter(array_map(
                static function (string $line): ?array {
                    $line = trim($line);
                    if ('' === $line) {
                        return null;
                    }

                    /** @var array{method: string, session: string, status: int, response_session: ?string} $decoded */
                    $decoded = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);

                    return $decoded;
                },
                explode("\n", (string) file_get_contents($headerLog)),
            )));

            $cancelNotification = null;
            foreach ($entries as $entry) {
                if ('notifications/cancelled' === $entry['method'] && $firstSession === $entry['session'] && 404 === $entry['status']) {
                    $cancelNotification = $entry;
                    break;
                }
            }
            $this->assertNotNull($cancelNotification, 'Legacy HTTP cancellation must POST notifications/cancelled and receive HTTP 404.');

            $recovered = $this->manager->callTool(
                'test-run-http-session',
                'http-session',
                'hello',
                ['name' => 'Bob'],
                new NullCancellationToken(),
                1,
            );
            $this->assertSame('Hello, Bob', $recovered['content'][0]['text']);

            $secondSession = trim((string) file_get_contents($stateFile));
            $this->assertNotSame('', $secondSession);
            $this->assertNotSame($firstSession, $secondSession);

            $entries = array_values(array_filter(array_map(
                static function (string $line): ?array {
                    $line = trim($line);
                    if ('' === $line) {
                        return null;
                    }

                    /** @var array{method: string, session: string, status: int, response_session: ?string} $decoded */
                    $decoded = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);

                    return $decoded;
                },
                explode("\n", (string) file_get_contents($headerLog)),
            )));
            $freshInitialize = null;
            $sessionlessPostInit = null;
            foreach ($entries as $entry) {
                if ('initialize' === $entry['method'] && '' === $entry['session'] && 200 === $entry['status'] && $secondSession === ($entry['response_session'] ?? null)) {
                    $freshInitialize = $entry;
                }
                if ('' === $entry['session'] && 'initialize' !== $entry['method'] && 400 === $entry['status']) {
                    $sessionlessPostInit = $entry;
                }
            }

            $this->assertNotNull($freshInitialize, 'Recovery must initialize a new session without the old id.');
            $this->assertNull($sessionlessPostInit, 'A sessionless post-init call would be rejected with HTTP 400 and must not appear.');

            $this->manager->disconnectAll('test-run-http-session');
        } finally {
            $cleanup();
        }
    }

    public function testCallbackFailureAfterConnectedServerDoesNotCorruptResults(): void
    {
        // Write an mcp.json with the fixture STDIO server
        $mcpConfig = [
            'mcpServers' => [
                'fixture' => [
                    'command' => \PHP_BINARY,
                    'args' => [$this->fixturePath],
                    'timeoutMs' => 10000,
                    'startupTimeoutMs' => 10000,
                ],
            ],
        ];
        file_put_contents(
            $this->projectDir.'/.hatfield/mcp.json',
            json_encode($mcpConfig, \JSON_PRETTY_PRINT),
        );

        $callbackError = new \RuntimeException('Catalog write disk full');
        $callbackCalled = false;

        $results = $this->manager->discover('test-run-cb', static function (array $cumulative) use ($callbackError, &$callbackCalled): void {
            $callbackCalled = true;
            throw $callbackError;
        });

        // Discover must still return connected result, not throw
        $this->assertArrayHasKey('fixture', $results);
        $this->assertSame('connected', $results['fixture']['status'], 'Connected status must survive callback failure');
        $this->assertTrue($callbackCalled, 'Callback should have been invoked');

        // Verify callback_failed warning was logged with correct attribution
        $cbWarnings = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'warning' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'discovery.callback_failed',
        ));
        $this->assertCount(1, $cbWarnings);
        $this->assertSame('test-run-cb', $cbWarnings[0]['context']['run_id']);
        $this->assertSame('fixture', $cbWarnings[0]['context']['server_name']);
        $this->assertSame($callbackError::class, $cbWarnings[0]['context']['error_class']);
        $this->assertStringContainsString('Catalog write disk full', $cbWarnings[0]['context']['error_message'] ?? '');

        // Connected log must still exist — discovery result was not reclassified
        $connectedLogs = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'info' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'discovery.server_connected',
        ));
        $this->assertCount(1, $connectedLogs);

        // Cleanup
        $this->manager->disconnectAll('test-run-cb');
    }

    public function testCallbackFailureAfterFailedServerDoesNotThrow(): void
    {
        $port = $this->findAvailablePort();
        $this->assertNotNull($port, 'No available port found for failed-HTTP test');

        $mcpConfig = [
            'mcpServers' => [
                'broken' => [
                    'url' => \sprintf('http://127.0.0.1:%d/mcp', $port),
                    'timeoutMs' => 2000,
                    'startupTimeoutMs' => 2000,
                ],
            ],
        ];
        file_put_contents(
            $this->projectDir.'/.hatfield/mcp.json',
            json_encode($mcpConfig, \JSON_PRETTY_PRINT),
        );

        $callbackCalled = false;

        $results = $this->manager->discover('test-run-fail-cb', static function (array $cumulative) use (&$callbackCalled): void {
            $callbackCalled = true;
            throw new \RuntimeException('Callback boom');
        });

        // Discover must still return failed result, not throw
        $this->assertArrayHasKey('broken', $results);
        $this->assertSame('failed', $results['broken']['status']);
        $this->assertTrue($callbackCalled, 'Callback should have been invoked');

        // Verify callback_failed warning exists
        $cbWarnings = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'warning' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'discovery.callback_failed',
        ));
        $this->assertCount(1, $cbWarnings);
        $this->assertSame('broken', $cbWarnings[0]['context']['server_name']);

        // Discovery failed log must still exist
        $failWarnings = array_values(array_filter(
            $this->logger->records,
            static fn (array $r): bool => 'warning' === $r['level']
                && ($r['context']['mcp_event'] ?? '') === 'discovery.server_failed',
        ));
        $this->assertCount(1, $failWarnings);
    }

    public function testCallbackInvokedOncePerServerResult(): void
    {
        $port = $this->findAvailablePort();
        $this->assertNotNull($port, 'No available port found for failed-HTTP test');

        $mcpConfig = [
            'mcpServers' => [
                'broken' => [
                    'url' => \sprintf('http://127.0.0.1:%d/mcp', $port),
                    'timeoutMs' => 2000,
                    'startupTimeoutMs' => 2000,
                ],
            ],
        ];
        file_put_contents(
            $this->projectDir.'/.hatfield/mcp.json',
            json_encode($mcpConfig, \JSON_PRETTY_PRINT),
        );

        $callCount = 0;
        $lastCumulative = null;

        $this->manager->discover('test-run-cb-count', static function (array $cumulative) use (&$callCount, &$lastCumulative): void {
            ++$callCount;
            $lastCumulative = $cumulative;
        });

        $this->assertSame(1, $callCount, 'Callback must be invoked exactly once per server');
        $this->assertNotNull($lastCumulative);
        $this->assertArrayHasKey('broken', $lastCumulative);
        $this->assertSame('failed', $lastCumulative['broken']['status']);
    }

    public function testSanitizeLogMessageRedactsSecrets(): void
    {
        $testCases = [
            'no secrets' => [
                'input' => 'Connection refused for tcp://127.0.0.1:9000',
                'mustNotContain' => [],
                'mustContain' => ['Connection refused'],
            ],
            'bearer token in error' => [
                'input' => 'HTTP 401: Bearer sk-abc123xyz-secret-token not authorized',
                'mustNotContain' => ['sk-abc123xyz-secret-token'],
                'mustContain' => ['<redacted>'],
            ],
            'authorization header' => [
                'input' => 'Failed with Authorization: Bearer gh_token_1234 and other info',
                'mustNotContain' => ['gh_token_1234'],
                'mustContain' => ['<redacted>'],
            ],
            'api_key in url string' => [
                'input' => 'Request to http://host?api_key=abcdef123456 failed',
                'mustNotContain' => ['abcdef123456'],
                'mustContain' => ['<redacted>'],
            ],
        ];

        foreach ($testCases as $label => $tc) {
            $sanitized = McpConnectionManager::sanitizeLogMessage($tc['input']);
            foreach ($tc['mustNotContain'] as $forbidden) {
                $this->assertStringNotContainsString(
                    $forbidden,
                    $sanitized,
                    \sprintf('[%s] Sanitized message must not contain "%s"', $label, $forbidden),
                );
            }
            foreach ($tc['mustContain'] as $required) {
                $this->assertStringContainsString(
                    $required,
                    $sanitized,
                    \sprintf('[%s] Sanitized message must contain "%s"', $label, $required),
                );
            }
        }

        $box = "\u{2500}";
        $this->assertTrue(mb_check_encoding($box, 'UTF-8'));
        $sanitizedUnicode = McpConnectionManager::sanitizeLogMessage(str_repeat($box, 600));
        $this->assertTrue(mb_check_encoding($sanitizedUnicode, 'UTF-8'));
        $this->assertStringEndsWith('...', $sanitizedUnicode);
        $this->assertStringContainsString($box, $sanitizedUnicode);
    }

    /**
     * @param list<array{name: string, description?: string|null, inputSchema: array}> $tools
     *
     * @return array{name: string, description?: string|null, inputSchema: array}|null
     */
    private function findTool(array $tools, string $name): ?array
    {
        foreach ($tools as $tool) {
            if (($tool['name'] ?? '') === $name) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * Find an available TCP port on localhost.
     */
    private function findAvailablePort(): ?int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0');
        if (false === $socket) {
            return null;
        }
        $address = stream_socket_get_name($socket, false);
        if (false === $address) {
            @fclose($socket);

            return null;
        }
        @fclose($socket);

        $parts = explode(':', $address);
        $port = (int) end($parts);

        return $port > 0 ? $port : null;
    }
}
