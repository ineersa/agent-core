<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Client;

use Ineersa\AgentCore\Contract\Hook\CancellationTokenInterface;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;

/**
 * Hatfield-owned contract for the broker-owned MCP connection manager.
 *
 * Maintains one {@see McpSdkClientAdapter} per (runId, serverName) in the
 * MCP broker process. STDIO servers are session-scoped keep-alive and
 * must never be duplicated across tool workers.
 *
 * This interface exists so handlers can depend on an abstraction rather
 * than a concrete class, keeping the concrete manager {@see McpConnectionManager}
 * eligible for `final`.
 */
interface McpConnectionManagerInterface
{
    /**
     * Discover tools from all enabled MCP servers for a given run.
     *
     * Loads the current MCP config, connects to each enabled server,
     * lists tools, and returns a map of server name → discovery result.
     *
     * On discovery failure for a server, the server is recorded as
     * failed but discovery continues for remaining servers.
     *
     * When {@see $onServerDiscovered} is provided, it is called after
     * each server's result is known (connected or failed) with the
     * cumulative discovery results so far.  Callers can use this to
     * publish partial catalogs incrementally so successful servers
     * are visible before slow or failing servers finish.
     *
     * The servers a client gave the session, by name, are connected after
     * the configured ones and reported the same way: the manager knows the
     * configured ones from the files, these only from the caller.
     *
     * @param string                                                                                                                                                                                                                                                          $runId              Session/run identifier
     * @param ?callable(array<string, array{status: 'connected'|'failed'|'needs_auth', transport: string, tools: list<array{name: string, description?: string|null, inputSchema: array<string, mixed>, outputSchema?: array<string, mixed>}>, errorMessage?: string}>): void $onServerDiscovered Called after each server result is known with cumulative results
     * @param array<string, McpServerDefinitionDTO>                                                                                                                                                                                                                           $clientServers      Servers the client of the session gave, by name
     *
     * @return array<string, array{status: 'connected'|'failed'|'needs_auth', transport: string, tools: list<array{name: string, description?: string|null, inputSchema: array<string, mixed>, outputSchema?: array<string, mixed>}>, errorMessage?: string}>
     */
    public function discover(string $runId, ?callable $onServerDiscovered = null, array $clientServers = []): array;

    /**
     * Reconnect and discover one enabled server without touching other clients.
     *
     * @return array{status: 'connected'|'failed'|'needs_auth', transport: string, tools: list<array{name: string, description?: string|null, inputSchema: array<string, mixed>, outputSchema?: array<string, mixed>}>, errorMessage?: string}
     */
    public function discoverServer(string $runId, McpServerDefinitionDTO $server): array;

    /**
     * Disconnect all clients for a given run.
     *
     * Used on session disconnect or graceful shutdown.
     * Individual disconnect failures are logged but do not prevent
     * cleanup of remaining servers.
     */
    public function disconnectAll(string $runId): void;

    /**
     * Call a tool on a connected MCP server.
     *
     * If no live client exists for this run/server, attempts reconnect
     * once before failing (does NOT rediscover/listTools).
     *
     * @param string               $runId      Session/run identifier
     * @param string               $serverName MCP server name
     * @param string               $toolName   Raw MCP tool name
     * @param array<string, mixed> $arguments  Tool arguments
     *
     * @return array{content: list<array<string, mixed>>, isError: bool, structuredContent?: mixed}
     *
     * @throws McpClientInvocationException  on missing client after reconnect or SDK connection failure during invocation
     * @throws McpClientConnectionException  on SDK failure while connecting
     * @throws McpClientInterruptedException on call interruption
     * @throws \Throwable                    on other connect or call failures
     */
    public function callTool(string $runId, string $serverName, string $toolName, array $arguments = [], ?CancellationTokenInterface $cancellationToken = null, ?int $timeoutSeconds = null): array;
}
