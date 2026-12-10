<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Catalog;

use Psr\Log\LoggerInterface;

/**
 * Drops from a session's catalog the servers an earlier client gave it and the client now attaching does not.
 *
 * The catalog outlives the servers a client gave, which no file keeps. MCP discovery for the attach runs on the
 * mcp queue and rewrites the catalog only once its first server is discovered; until then every request would be
 * offered the tools of a server nothing can reconnect. Called synchronously before the attach can make the
 * session run a turn, through the catalog store, never through the queue.
 */
final readonly class McpClientServerCatalogPruner
{
    public function __construct(
        private McpToolCatalogStoreInterface $catalogStore,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $clientServers The servers the attaching client gives the session, in the shape of configured ones
     */
    public function keepOnlyClientServers(string $runId, array $clientServers): void
    {
        $clientServerNames = [];
        foreach ($clientServers as $definition) {
            $name = $definition['name'] ?? null;
            // A whole-number name would not stay a name as an array key, and MCP refuses it.
            if (\is_string($name) && '' !== $name && !\is_int(array_key_first([$name => true]))) {
                $clientServerNames[] = $name;
            }
        }
        $catalog = $this->catalogStore->read($runId);
        if (null === $catalog) {
            return;
        }

        $servers = array_filter(
            $catalog->servers,
            static fn (McpServerCatalogEntryDTO $entry): bool => !$entry->client || \in_array($entry->serverName, $clientServerNames, true),
        );
        if (\count($servers) === \count($catalog->servers)) {
            return;
        }

        // A new generation, so readers see the change; the initialize that follows counts on from it.
        $this->catalogStore->write($runId, new McpToolCatalogDTO(
            schemaVersion: $catalog->schemaVersion,
            runId: $catalog->runId,
            generatedAt: $catalog->generatedAt,
            generation: $catalog->generation + 1,
            configHash: $catalog->configHash,
            servers: $servers,
        ));

        $this->logger->info('MCP catalog dropped servers an earlier client gave', [
            'component' => 'mcp',
            'event_type' => 'catalog.client_servers_dropped',
            'mcp_event' => 'catalog.client_servers_dropped',
            'run_id' => $runId,
            'session_id' => $runId,
            'server_count' => \count($catalog->servers) - \count($servers),
            'generation' => $catalog->generation + 1,
        ]);
    }
}
