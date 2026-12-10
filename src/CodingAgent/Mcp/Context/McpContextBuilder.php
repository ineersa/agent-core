<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Context;

use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolNameMapper;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpServerAvailabilityEnum;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandler;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Psr\Log\LoggerInterface;

/**
 * Generated context from the configuration and the servers a session's client gave; never connects,
 * registers tools or reads a catalog, so it lists servers without promising they are connected.
 */
final readonly class McpContextBuilder
{
    public function __construct(
        private McpConfigLoader $config,
        private CodeModeConfig $codeMode,
        private LoggerInterface $logger,
        private ToolFilterRuntimeConfig $toolFilters,
        private ToolRegistryInterface $registry,
    ) {
    }

    /**
     * The name and description of each server a client gave a session, in the shape of configured ones.
     *
     * @param list<array<string, mixed>> $definitions
     *
     * @return array<string, string>
     */
    public static function clientServers(array $definitions): array
    {
        $servers = [];
        foreach ($definitions as $definition) {
            $name = $definition['name'] ?? null;
            // A whole-number name would not stay a name as an array key, and MCP refuses it.
            if (\is_string($name) && '' !== $name && !\is_int(array_key_first([$name => true]))) {
                $servers[$name] = \is_string($definition['description'] ?? null) ? $definition['description'] : '';
            }
        }

        return $servers;
    }

    /**
     * @param list<string>|null     $allowedMcpTools Final scoped MCP names; null is the parent's global scope
     * @param array<string, string> $clientServers   Servers the session's client gave, by name, with their description ('' for none)
     */
    public function build(?array $allowedMcpTools = null, bool $codeModeAllowed = true, array $clientServers = []): string
    {
        if (!$this->codeMode->enabled || !$codeModeAllowed) {
            return '';
        }
        $parentScope = null === $allowedMcpTools;
        if ($parentScope) {
            // Read the existing runtime filters, not catalog readiness. Native
            // code_mode must actually be available, not just globally enabled.
            if (null === $this->registry->toolDefinition(CodeModeTool::NAME)) {
                return '';
            }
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

            return '';
        }

        // A server a client gave can declare no availability, so it is for every agent, as the
        // grant treats it; a configured server of the same name is the one MCP connects.
        foreach ($clientServers as $alias => $description) {
            $servers[$alias] ??= ['description' => $description, 'forAll' => true];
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
            // With code mode on, every MCP server is reached through mcp_tool() whatever its discovery setting.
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
            $description = trim($server['description']);
            $lines[] = $alias.': '.('' !== $description ? $description : 'use describeServer()');
        }

        // The line explaining the listing appears only with servers to list.
        return [] === $lines ? '' : "<mcp_servers>\nMCP servers in your scope; code_mode scripts discover and call their permitted tools. Servers may still be connecting.\n".implode("\n", $lines)."\n</mcp_servers>";
    }
}
