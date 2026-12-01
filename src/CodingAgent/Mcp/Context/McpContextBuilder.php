<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Context;

use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolNameMapper;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpServerAvailabilityEnum;
use Psr\Log\LoggerInterface;

/** Configuration-derived generated context; never connects, registers tools or reads a catalog. */
final readonly class McpContextBuilder
{
    public function __construct(
        private McpConfigLoader $config,
        private CodeModeConfig $codeMode,
        private LoggerInterface $logger,
    ) {
    }

    /** @param list<string>|null $allowedMcpTools Final scoped MCP names; null is the parent's global scope. */
    public function build(?array $allowedMcpTools = null, bool $codeModeAllowed = true): string
    {
        if (!$this->codeMode->enabled || !$codeModeAllowed) {
            return '';
        }
        try {
            $servers = $this->config->load()->servers;
        } catch (\RuntimeException $exception) {
            // MCP is optional. Its normal initialization still reports the config
            // error; generating instructions must not turn it into a launch failure.
            $this->logger->warning('MCP generated context unavailable: {error}', [
                'component' => 'mcp', 'event_type' => 'context.unavailable',
                'run_id' => null, 'session_id' => null,
                'error' => $exception->getMessage(), 'exception' => $exception,
            ]);

            return '';
        }

        $permitted = [];
        if (null !== $allowedMcpTools) {
            foreach ($allowedMcpTools as $tool) {
                $matches = [];
                foreach ($servers as $alias => $server) {
                    if (str_starts_with($tool, McpToolNameMapper::serverPrefix($alias))) {
                        $matches[] = $alias;
                    }
                }
                // Runtime names alone cannot disambiguate overlapping/sanitized
                // aliases. Do not advertise another server on a guessed grant.
                if (1 === \count($matches)) {
                    $permitted[$matches[0]] = true;
                }
            }
        }

        $lines = [];
        foreach ($servers as $alias => $server) {
            if ('codemode' !== $server->discovery || !$server->enabled) {
                continue;
            }
            if (null === $allowedMcpTools ? McpServerAvailabilityEnum::All !== $server->availability : !isset($permitted[$alias])) {
                continue;
            }
            $description = trim($server->description ?? '');
            $lines[] = $alias.': '.('' !== $description ? $description : 'use describeServer()');
        }

        return [] === $lines ? '' : "<mcp_servers>\n".implode("\n", $lines)."\n</mcp_servers>";
    }
}
