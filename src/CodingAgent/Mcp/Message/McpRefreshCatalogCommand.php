<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Message;

/**
 * Lifecycle command: refresh the MCP tool catalog for active servers.
 *
 * Routed to the `mcp` Messenger transport.
 */
final readonly class McpRefreshCatalogCommand
{
    public function __construct(
        public string $runId,
        public string $correlationId = '',
        public ?string $serverName = null,
    ) {
    }
}
