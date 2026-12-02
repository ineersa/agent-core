<?php

declare(strict_types=1);

namespace Ineersa\Tui\CompactHeader;

use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\CodingAgent\Mcp\Catalog\McpServerCatalogStatusEnum;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolDefinitionDTO;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpServerAvailabilityEnum;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Builds /mcp status snapshots from mcp.json + session mcp-tools.json.
 *
 * Lives in CompactHeader because that layer already has Deptrac permission
 * to read AppMcpCatalog / AppMcpConfig; TuiListener must not.
 */
final class McpStatusSnapshotProvider
{
    public function __construct(
        private readonly McpToolCatalogStoreInterface $catalogStore,
        private readonly McpConfigLoader $mcpConfigLoader,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function build(string $sessionId): McpStatusSnapshot
    {
        $catalogError = null;
        try {
            $catalog = '' !== $sessionId ? $this->catalogStore->read($sessionId) : null;
        } catch (\Throwable $e) {
            $catalog = null;
            $catalogError = '' !== $e->getMessage() ? $e->getMessage() : $e::class;
            $this->logger->warning('MCP status catalog read failed', [
                'component' => 'mcp', 'event_type' => 'catalog.status_read_failed',
                'run_id' => $sessionId, 'session_id' => $sessionId, 'error_message' => $catalogError,
            ]);
        }
        $catalogServers = $catalog->servers ?? [];
        $configError = null;
        try {
            $config = $this->mcpConfigLoader->load();
        } catch (\Throwable $e) {
            $message = trim($e->getMessage());
            if ('' === $message) {
                $message = $e::class;
            }

            $config = null;
            $configError = $e::class.': '.$message;
            $this->logger->warning('MCP status config load failed', [
                'component' => 'mcp', 'event_type' => 'catalog.status_config_failed',
                'run_id' => $sessionId, 'session_id' => $sessionId, 'error_message' => DiagnosticMessageSanitizer::sanitize($message),
            ]);
        }

        $definitions = $config->servers ?? [];
        // The compact header summarizes discovered entries, including stale
        // entries until the consumer publishes a replacement snapshot.
        $headerEntries = [];
        ksort($catalogServers, \SORT_STRING);
        foreach ($catalogServers as $entry) {
            $connected = McpServerCatalogStatusEnum::CONNECTED === $entry->status;
            $headerEntries[] = new McpServerHeaderEntry(
                name: $entry->serverName,
                toolCount: $connected ? \count($entry->tools) : null,
                isConnected: $connected,
                needsAuth: McpServerCatalogStatusEnum::NEEDS_AUTH === $entry->status,
                isGlobal: ($definitions[$entry->serverName]->availability ?? McpServerAvailabilityEnum::All) === McpServerAvailabilityEnum::All,
            );
        }

        $names = array_keys($definitions);
        sort($names, \SORT_STRING);

        $views = [];
        foreach ($names as $name) {
            $def = $definitions[$name];
            $transport = null !== $def->transportType ? $def->transportType->value : 'unknown';
            $entry = $catalogServers[$name] ?? null;

            if (null === $entry) {
                $views[] = new McpServerStatusView(
                    name: $name,
                    transport: $transport,
                    status: 'not_initialized',
                );
                continue;
            }

            if (McpServerCatalogStatusEnum::CONNECTED === $entry->status) {
                $toolNames = array_map(
                    static fn (McpToolDefinitionDTO $tool): string => $tool->hatfieldName,
                    $entry->tools,
                );
                $views[] = new McpServerStatusView(
                    name: $name,
                    transport: $transport,
                    status: 'connected',
                    toolNames: $toolNames,
                );
                continue;
            }

            $views[] = new McpServerStatusView(
                name: $name,
                transport: $transport,
                status: $entry->status->value,
                errorMessage: $entry->errorMessage,
            );
        }

        return new McpStatusSnapshot(
            servers: $views,
            configError: $configError,
            headerEntries: $headerEntries,
            catalogError: $catalogError,
            generation: $catalog->generation ?? 0,
            invalidated: null !== $catalog && $catalog->generation > 0 && [] === $catalogServers,
        );
    }
}
