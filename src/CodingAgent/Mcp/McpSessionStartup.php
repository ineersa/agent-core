<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp;

use Ineersa\AgentCore\Contract\Tool\DiagnosticMessageSanitizer;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogDTO;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolCatalogStoreInterface;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpServerDefinitionDTO;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Psr\Log\LoggerInterface;

/** Publish startup before either queue can race ahead. Reconnect does not restart the wait. */
final readonly class McpSessionStartup
{
    public function __construct(
        private McpSessionLifecycleDispatcher $dispatcher,
        private McpToolCatalogStoreInterface $catalogs,
        private McpConfigLoader $config,
        private ToolFilterRuntimeConfig $filters,
        private LoggerInterface $logger,
    ) {
    }

    /** @param list<array<string, mixed>> $clientServers */
    public function initialize(string $runId, string $reason, array $clientServers): void
    {
        // A previous client's schemas are stale even when a new client gives a server of the same name.
        $timeoutMs = $this->startupBudget($runId, [] !== $clientServers);
        try {
            $previous = $this->catalogs->read($runId);
            $generation = ($previous->generation ?? 0) + 1;
            if (null !== $previous || $timeoutMs > 0) {
                $this->catalogs->write($runId, new McpToolCatalogDTO(
                    runId: $runId,
                    generation: $generation,
                    startupDeadline: $timeoutMs > 0 ? hrtime(true) / 1e9 + $timeoutMs / 1000 : null,
                ));
            }
        } catch (\RuntimeException $error) {
            // Never offer a previous client's tools if their removal failed.
            if (isset($previous) && [] !== $previous->servers) {
                throw $error;
            }
            $this->logCatalogFailure($runId, $error);
            $timeoutMs = 0;
        }

        if (!$this->dispatcher->dispatchInitialize($runId, $reason, $clientServers) && $timeoutMs > 0) {
            try {
                $this->catalogs->write($runId, McpToolCatalogDTO::empty($runId, $generation));
            } catch (\RuntimeException $error) {
                $this->logCatalogFailure($runId, $error);
            }
        }
    }

    private function logCatalogFailure(string $runId, \RuntimeException $error): void
    {
        $this->logger->warning('Could not publish MCP startup state', [
            'component' => 'mcp', 'event_type' => 'mcp.startup_catalog_failed',
            'run_id' => $runId, 'session_id' => $runId,
            'error_message' => DiagnosticMessageSanitizer::sanitize($error->getMessage()),
        ]);
    }

    private function startupBudget(string $runId, bool $hasClientServers): int
    {
        if (['none'] === ToolFilterRuntimeConfig::parseToolNameList($this->filters->tools)) {
            return 0;
        }

        try {
            // ACP supplies no timeout. One budget for the whole queue, not one wait per server.
            $budget = $hasClientServers ? McpServerDefinitionDTO::DEFAULT_STARTUP_TIMEOUT_MS : 0;
            foreach ($this->config->load()->servers as $server) {
                $budget = max($budget, $server->startupTimeoutMs);
            }

            return $budget;
        } catch (\RuntimeException $error) {
            $this->logger->warning('Cannot determine MCP startup timeout; continuing without waiting', [
                'component' => 'mcp', 'event_type' => 'mcp.startup_config_failed',
                'run_id' => $runId, 'session_id' => $runId,
                'error_message' => DiagnosticMessageSanitizer::sanitize($error->getMessage()),
            ]);

            return 0;
        }
    }
}
