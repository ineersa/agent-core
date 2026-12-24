<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Message;

/**
 * Lifecycle command: initialize MCP connections for a session.
 *
 * Dispatched during start_run and attach so the MCP consumer (Phase 1)
 * can load config, log enabled server counts, and later (Phase 3)
 * establish SDK connections and discover tool catalogs.
 *
 * This message is routed to the dedicated `mcp` Messenger transport.
 * In controller mode (session queues) it lands in the mcp consumer;
 * outside the controller (sync://) it runs synchronously on the
 * command bus.
 *
 * App-layer (not AgentCore domain) — extends no base message.
 */
final readonly class McpInitializeSessionCommand
{
    /**
     * @param string                     $runId         the session/run identifier (session_id === run_id)
     * @param string                     $reason        why initialization was triggered: 'start_run' | 'attach' | 'worker_replaced'
     * @param string                     $correlationId unique idempotency key auto-generated if empty
     * @param list<array<string, mixed>> $clientServers MCP servers the client of the session gave, each in the shape of a configured one
     */
    public function __construct(
        public string $runId,
        public string $reason = 'start_run',
        public string $correlationId = '',
        public array $clientServers = [],
        public ?string $brokerEndpoint = '',
    ) {
    }
}
