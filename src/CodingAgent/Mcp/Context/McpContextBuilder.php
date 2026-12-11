<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Context;

use Ineersa\CodingAgent\Mcp\Catalog\McpToolNameMapper;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpServerAvailabilityEnum;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandler;
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use Psr\Log\LoggerInterface;

/**
 * The system prompt's `<mcp_servers>` block, from the configuration alone: it never connects,
 * registers tools or reads a catalog, so it says nothing of a server's state. `hatfield mcp
 * servers` reports that, for the same servers.
 */
final readonly class McpContextBuilder
{
    public function __construct(
        private McpConfigLoader $config,
        private LoggerInterface $logger,
        private ToolFilterRuntimeConfig $toolFilters,
        private ToolRegistryInterface $registry,
    ) {
    }

    /**
     * Lists the servers in scope on the `cli` surface, with bash, where `hatfield mcp` reaches every server.
     * Otherwise nothing is listed: every server's tools are declared to the model.
     *
     * @param list<string>|null $allowedMcpTools Final scoped MCP names; null is the parent's global scope
     */
    public function build(?array $allowedMcpTools = null, bool $bashAllowed = true): string
    {
        $lines = [];
        foreach ($this->servers($allowedMcpTools, $bashAllowed) as $alias => $description) {
            $lines[] = '' !== $description ? $alias.': '.$description : $alias;
        }

        // The line explaining the listing appears only with servers to list.
        return [] === $lines ? '' : "<mcp_servers>\nMCP servers in your scope, reached with `hatfield mcp` in bash:\n".implode("\n", $lines)."\n</mcp_servers>";
    }

    /**
     * The configured servers in scope, in configuration order, with their configured description
     * ('' without one); empty off the `cli` surface or without bash.
     *
     * @param list<string>|null $allowedMcpTools Final scoped MCP names; null is the parent's global scope
     *
     * @return array<string, string>
     */
    public function servers(?array $allowedMcpTools = null, bool $bashAllowed = true): array
    {
        $parentScope = null === $allowedMcpTools;
        // Read the existing runtime filters, not catalog readiness: for the parent, the
        // tool must actually be available, not just globally enabled.
        $cli = ToolSurfaceModeEnum::Cli === $this->toolFilters->surface && $bashAllowed
            && (!$parentScope || null !== $this->registry->toolDefinition(BashTool::NAME));
        if (!$cli) {
            return [];
        }
        if ($parentScope) {
            if ('' !== $this->toolFilters->tools) {
                // Explicit CLI allowlists are validated against registered tools.
                // Only MCP-owned entries can establish a server grant; a native
                // tool with a matching namespace must never advertise an MCP.
                $allowedMcpTools = [];
                foreach ($this->registry->activeToolDefinitions() as $tool) {
                    if ($tool->handler instanceof McpToolHandler) {
                        $allowedMcpTools[] = $tool->name;
                    }
                }
            }
        }
        try {
            $servers = [];
            foreach ($this->config->load()->servers as $alias => $server) {
                // Every enabled alias, so that a grant's prefix matching sees them all.
                if ($server->enabled) {
                    $servers[$alias] = ['description' => $server->description ?? '', 'forAll' => McpServerAvailabilityEnum::All === $server->availability];
                }
            }
        } catch (\RuntimeException $exception) {
            // MCP is optional. Its normal initialization still reports the config
            // error; generating instructions must not turn it into a launch failure.
            $this->logger->warning('MCP generated context unavailable: {error}', [
                'component' => 'mcp', 'event_type' => 'context.unavailable',
                'run_id' => null, 'session_id' => null,
                'error' => $exception->getMessage(), 'exception' => $exception,
            ]);

            return [];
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

        $scoped = [];
        foreach ($servers as $alias => $server) {
            if ($parentScope && !$server['forAll']) {
                continue;
            }
            if (null !== $allowedMcpTools && !isset($permitted[$alias])) {
                continue;
            }
            // With only a denylist and no catalog, we cannot prove that an
            // affected server retains another permitted tool. Omit its summary
            // conservatively; actual discovery/execution permissions are unchanged.
            if ($parentScope && null === $allowedMcpTools) {
                foreach (ToolFilterRuntimeConfig::parseToolNameList($this->toolFilters->toolsExcluded) as $excluded) {
                    if (str_starts_with($excluded, McpToolNameMapper::serverPrefix($alias))) {
                        continue 2;
                    }
                }
            }
            $scoped[$alias] = trim($server['description']);
        }

        return $scoped;
    }
}
