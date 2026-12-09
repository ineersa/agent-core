<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Client;

use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\CodingAgent\Mcp\Auth\McpAuthenticatorFactory;
use Ineersa\CodingAgent\Mcp\Auth\McpOAuthDiagnostic;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Exception\McpInteractionRequiredException;
use Psr\Log\LoggerInterface;

/**
 * Broker-owned MCP connection manager.
 *
 * Maintains one {@see McpClientInterface} per (runId, serverName) in the
 * MCP broker process. STDIO servers are session-scoped keep-alive and
 * must never be duplicated across tool workers.
 *
 * This manager lives inside the single mcp Messenger consumer so the
 * "one client per server" invariant is enforced naturally by the process
 * boundary — there is exactly one mcp consumer per controller session.
 */
final class McpConnectionManager implements McpConnectionManagerInterface
{
    /**
     * Active clients keyed by "runId:serverName".
     *
     * @var array<string, McpClientInterface>
     */
    private array $clients = [];

    /**
     * The servers a client gave a run, by run and name. No file holds them, so a reconnect reads them here.
     *
     * @var array<string, array<string, McpServerDefinitionDTO>>
     */
    private array $clientServers = [];

    public function __construct(
        private readonly McpConfigLoader $configLoader,
        private readonly McpSdkClientFactory $clientFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function discover(string $runId, ?callable $onServerDiscovered = null, array $clientServers = []): array
    {
        $results = [];

        try {
            $config = $this->configLoader->load();
        } catch (\Throwable $e) {
            $this->logger->warning('MCP config load failed during discovery', [
                'component' => 'mcp',
                'event_type' => 'discovery.config_failed',
                'mcp_event' => 'discovery.config_failed',
                'run_id' => $runId,
                'session_id' => $runId,
                'error_class' => $e::class,
                'error_message' => self::sanitizeLogMessage($e->getMessage()),
            ]);

            return $results;
        }

        // The servers the client gave follow the configured ones, and are connected and reported the same way.
        $this->clientServers[$runId] = $clientServers;
        foreach ([...$config->servers, ...$clientServers] as $serverName => $server) {
            $results[$serverName] = $this->discoverServer($runId, $server);

            // Callback runs OUTSIDE the discovery try/catch — discovery
            // result is final before the callback fires.  Callback failures
            // (e.g. catalog write error, stale partial catalog) must never
            // corrupt $results or propagate out of discover().
            if (null !== $onServerDiscovered) {
                try {
                    $onServerDiscovered($results);
                } catch (\Throwable $cbError) {
                    $this->logger->warning('MCP discovery callback failed — partial catalog may be stale', [
                        'component' => 'mcp',
                        'event_type' => 'discovery.callback_failed',
                        'mcp_event' => 'discovery.callback_failed',
                        'run_id' => $runId,
                        'session_id' => $runId,
                        'server_name' => $serverName,
                        'error_class' => $cbError::class,
                        'error_message' => self::sanitizeLogMessage($cbError->getMessage()),
                    ]);
                }
            }
        }

        return $results;
    }

    public function discoverServer(string $runId, McpServerDefinitionDTO $server): array
    {
        $serverName = $server->name;
        $transport = null !== $server->transportType
            ? $server->transportType->value
            : 'unknown';

        // Log before blocking connect so operators see which server
        // discovery is in progress — especially important for slow
        // STDIO servers that can delay overall catalog visibility.
        $this->logger->info('MCP server discovery starting', [
            'component' => 'mcp',
            'event_type' => 'discovery.server_starting',
            'mcp_event' => 'discovery.server_starting',
            'run_id' => $runId,
            'session_id' => $runId,
            'server_name' => $serverName,
            'transport' => $transport,
        ]);

        $clientKey = $this->clientKey($runId, $serverName);
        $client = null;

        try {
            // Disconnect any existing client for this run/server before
            // reconnecting — ensures clean state on refresh/resume.
            $this->disconnectServer($runId, $serverName);

            $client = $this->clientFactory->create($server);
            $client->connect();

            $tools = $client->listTools();

            // Keep client alive for future tool calls
            $this->clients[$clientKey] = $client;

            $result = [
                'status' => 'connected',
                'transport' => $transport,
                'tools' => $tools,
            ];

            $this->logger->info('MCP server connected and tools discovered', [
                'component' => 'mcp',
                'event_type' => 'discovery.server_connected',
                'mcp_event' => 'discovery.server_connected',
                'run_id' => $runId,
                'session_id' => $runId,
                'server_name' => $serverName,
                'transport' => $transport,
                'tool_count' => \count($tools),
            ]);
        } catch (\Throwable $e) {
            // Record discovery failure without exposing raw config or env values.
            $sanitize = 'http' === $transport && !McpAuthenticatorFactory::hasAuthorizationHeader($server)
                ? static fn (string $message): string => McpOAuthDiagnostic::sanitize($message, $server)
                : self::sanitizeLogMessage(...);
            $message = $e instanceof McpInteractionRequiredException ? $e->getMessage() : $sanitize($e->getMessage());
            unset($this->clients[$clientKey]);
            if (null !== $client) {
                try {
                    $client->disconnect();
                } catch (\Throwable $cleanupError) {
                    $this->logger->warning('MCP discovery disconnect failed', [
                        'component' => 'mcp', 'event_type' => 'discovery.disconnect_failed',
                        'run_id' => $runId, 'session_id' => $runId, 'server_name' => $serverName,
                        'error_message' => $sanitize($cleanupError->getMessage()),
                    ]);
                }
            }
            $result = [
                'status' => $e instanceof McpInteractionRequiredException ? 'needs_auth' : 'failed',
                'transport' => $transport,
                'tools' => [],
                'errorMessage' => $message,
            ];

            $this->logger->warning('MCP server discovery failed', [
                'component' => 'mcp',
                'event_type' => 'discovery.server_failed',
                'mcp_event' => 'discovery.server_failed',
                'run_id' => $runId,
                'session_id' => $runId,
                'server_name' => $serverName,
                'transport' => $transport,
                'error_class' => $e::class,
                'error_message' => $message,
            ]);
        }

        return $result;
    }

    public function disconnectAll(string $runId): void
    {
        // A server the client gave ends with the run as well: only a new start or attach brings it back.
        unset($this->clientServers[$runId]);

        $prefix = $runId.':';

        foreach ($this->clients as $key => $client) {
            if (!str_starts_with($key, $prefix)) {
                continue;
            }

            $serverName = substr($key, \strlen($prefix));

            try {
                $client->disconnect();
                $this->logger->debug('MCP server disconnected (shutdown)', [
                    'component' => 'mcp',
                    'event_type' => 'server.disconnected',
                    'mcp_event' => 'server.disconnected',
                    'run_id' => $runId,
                    'session_id' => $runId,
                    'server_name' => $serverName,
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('MCP server disconnect error during shutdown', [
                    'component' => 'mcp',
                    'event_type' => 'server.disconnect_failed',
                    'mcp_event' => 'server.disconnect_failed',
                    'run_id' => $runId,
                    'session_id' => $runId,
                    'server_name' => $serverName,
                    'error_class' => $e::class,
                    'error_message' => self::sanitizeLogMessage($e->getMessage()),
                ]);
            }

            unset($this->clients[$key]);
        }
    }

    /**
     * Produce a diagnostic-safe error message for log/catalog use.
     *
     * Applies truncation and redacts common secret-bearing substrings
     * (bearer tokens, authorization headers, api_key, token, password, secret).
     * Never includes raw command args, env values, headers, or tokens.
     */
    public static function sanitizeLogMessage(string $message): string
    {
        return DiagnosticMessageSanitizer::sanitize($message);
    }

    /**
     * {@inheritDoc}
     *
     * Caller interruption preserves a still-connected client. If interruption
     * leaves the SDK disconnected, the client is evicted like other failures
     * so the next call reconnects. Other failures still disconnect.
     */
    public function callTool(string $runId, string $serverName, string $toolName, array $arguments = [], ?CancellationTokenInterface $cancellationToken = null, ?int $timeoutSeconds = null): array
    {
        $client = $this->getClient($runId, $serverName);

        if (null === $client) {
            // Attempt reconnect once before failing
            $this->reconnectServer($runId, $serverName);
            $client = $this->getClient($runId, $serverName);
        }

        if (null === $client) {
            throw new McpClientInvocationException(\sprintf('MCP server "%s" is not connected after reconnect attempt.', $serverName));
        }

        try {
            return $client->callTool($toolName, $arguments, $cancellationToken, $timeoutSeconds);
        } catch (McpClientInterruptedException $e) {
            if (!$client->isConnected()) {
                $this->disconnectServer($runId, $serverName);
            }

            throw $e;
        } catch (\Throwable $e) {
            $this->disconnectServer($runId, $serverName);

            throw $e;
        }
    }

    private function getClient(string $runId, string $serverName): ?McpClientInterface
    {
        return $this->clients[$this->clientKey($runId, $serverName)] ?? null;
    }

    private function disconnectServer(string $runId, string $serverName): void
    {
        $key = $this->clientKey($runId, $serverName);
        if (isset($this->clients[$key])) {
            try {
                $this->clients[$key]->disconnect();
                $this->logger->debug('MCP server disconnected', [
                    'component' => 'mcp',
                    'event_type' => 'server.disconnected',
                    'mcp_event' => 'server.disconnected',
                    'run_id' => $runId,
                    'session_id' => $runId,
                    'server_name' => $serverName,
                ]);
            } catch (\Throwable $e) {
                // Disconnect failure is non-fatal — log and continue cleanup.
                $this->logger->warning('MCP server disconnect error', [
                    'component' => 'mcp',
                    'event_type' => 'server.disconnect_failed',
                    'mcp_event' => 'server.disconnect_failed',
                    'run_id' => $runId,
                    'session_id' => $runId,
                    'server_name' => $serverName,
                    'error_class' => $e::class,
                    'error_message' => self::sanitizeLogMessage($e->getMessage()),
                ]);
            }

            unset($this->clients[$key]);
        }
    }

    /**
     * Build an internal client-lookup key.
     */
    private function clientKey(string $runId, string $serverName): string
    {
        return $runId.':'.$serverName;
    }

    /**
     * Reconnect to a single MCP server for a given run.
     *
     * Disconnects any existing client, creates a fresh one,
     * and connects it.  Used as a one-shot recovery when a live
     * client is missing at tool-call time.
     *
     * Connection failures propagate to the invoking tool; a missing
     * server configuration leaves the client absent.
     */
    private function reconnectServer(string $runId, string $serverName): void
    {
        // Clean up any existing client first
        $this->disconnectServer($runId, $serverName);

        $config = $this->configLoader->load();

        $server = $config->servers[$serverName] ?? $this->clientServerNamed($serverName);
        if (null === $server) {
            $this->logger->warning('MCP server not found in config during reconnect', [
                'component' => 'mcp',
                'event_type' => 'client.reconnect_server_not_found',
                'mcp_event' => 'client.reconnect_server_not_found',
                'run_id' => $runId,
                'session_id' => $runId,
                'server_name' => $serverName,
            ]);

            return;
        }

        $client = $this->clientFactory->create($server);
        $client->connect();
        $this->clients[$this->clientKey($runId, $serverName)] = $client;

        $this->logger->info('MCP server reconnected for tool call', [
            'component' => 'mcp',
            'event_type' => 'client.reconnected',
            'mcp_event' => 'client.reconnected',
            'run_id' => $runId,
            'session_id' => $runId,
            'server_name' => $serverName,
        ]);
    }

    /**
     * A server a client gave, of this run or of another: the tools a child run calls are those its parent
     * was given, and this process serves one session.
     */
    private function clientServerNamed(string $serverName): ?McpServerDefinitionDTO
    {
        foreach ($this->clientServers as $servers) {
            if (isset($servers[$serverName])) {
                return $servers[$serverName];
            }
        }

        return null;
    }
}
