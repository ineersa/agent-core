<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp;

use Ineersa\CodingAgent\Mcp\Message\McpInitializeSessionCommand;
use Ineersa\CodingAgent\Mcp\Message\McpRefreshCatalogCommand;
use Ineersa\CodingAgent\Runtime\Messenger\SessionSqliteQueueEnv;
use Ineersa\CodingAgent\Utility\EnvironmentVariableReader;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Dispatches MCP lifecycle commands from the session client layer.
 *
 * Called on start_run and attach so the MCP consumer receives
 * an initialize command.  Failure to dispatch is logged but never
 * propagated — MCP is optional infrastructure and must not block
 * normal session flow.
 *
 * Intentionally safe for both synchronous (sync://, in-memory://) and
 * controller (session queue) transports.
 *
 * Also keeps, per run, the servers the client of the session gave: nothing else in this process has them, and an
 * MCP consumer launched in place of one that ended needs them again.
 */
final class McpSessionLifecycleDispatcher
{
    /**
     * The servers the client gave each run, as last dispatched. A consumer launched in place of one that ended
     * keeps nothing, and no file keeps them.
     *
     * A numeric id is kept as an integer key, as PHP keeps any key that is a whole number: session ids are database
     * integers in string form, so every real one is. It is made a string again where it is read.
     *
     * @var array<int|string, list<array<string, mixed>>>
     */
    private array $clientServers = [];

    public function __construct(
        private readonly MessageBusInterface $commandBus,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Dispatch an MCP initialize command for the given session.
     *
     * @param string                     $runId         the run/session identifier
     * @param string                     $reason        why initialization was triggered: 'start_run' | 'attach' | 'worker_replaced'
     * @param list<array<string, mixed>> $clientServers MCP servers the client of the session gave, each in the shape of a configured one
     */
    public function dispatchInitialize(string $runId, string $reason, array $clientServers = []): bool
    {
        // Kept as last dispatched: an initialize that gives a run no server replaces what an earlier one gave, as
        // it does for the consumer.
        $this->clientServers[$runId] = $clientServers;

        $correlationId = bin2hex(random_bytes(12));

        try {
            $this->commandBus->dispatch(new McpInitializeSessionCommand(
                runId: $runId,
                reason: $reason,
                correlationId: $correlationId,
                clientServers: $clientServers,
                brokerEndpoint: (string) EnvironmentVariableReader::read(SessionSqliteQueueEnv::ENDPOINT_PATH),
            ));

            return true;
        } catch (\Throwable $e) {
            // Dispatch failure is non-fatal — MCP is optional infrastructure.
            // The session continues without MCP tools. error_class in context
            // distinguishes transport failures (ExceptionInterface) from bugs.
            $this->logger->warning('Failed to dispatch MCP initialize command', [
                'component' => 'mcp',
                'event_type' => 'dispatch.initialize.failed',
                'mcp_event' => 'dispatch.initialize.failed',
                'run_id' => $runId,
                'session_id' => $runId,
                'reason' => $reason,
                'correlation_id' => $correlationId,
                'error_class' => $e::class,
                'error_message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * For an MCP consumer launched in place of one that ended: initializes again every run that was given servers
     * by its client, with the servers it was given. The new process connected none of them and has no definition
     * of them, so every call of one of their tools failed until the session runtime was restarted. The configured
     * servers of those runs are connected again too, and their catalogs written again.
     */
    public function dispatchInitializeAgainForAReplacedConsumer(): void
    {
        foreach ($this->clientServers as $runId => $clientServers) {
            if ([] !== $clientServers) {
                // The key is an integer for a numeric id, and a string is what the command takes.
                $this->dispatchInitialize((string) $runId, 'worker_replaced', $clientServers);
            }
        }
    }

    /**
     * Dispatch an MCP catalog refresh (one server or all servers) for the given session.
     *
     * Unlike initialize, refresh failures are propagated so the TUI can report
     * that reconnect was not accepted by the bus.
     */
    public function dispatchRefresh(string $runId, ?string $serverName = null, ?string $correlationId = null): void
    {
        $correlationId ??= bin2hex(random_bytes(12));

        $this->commandBus->dispatch(new McpRefreshCatalogCommand(
            runId: $runId,
            correlationId: $correlationId,
            serverName: $serverName,
        ));
    }
}
