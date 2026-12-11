<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Context;

use Ineersa\CodingAgent\Config\CodeModeConfig;
use Ineersa\CodingAgent\Mcp\Catalog\McpToolNameMapper;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Mcp\Config\McpServerAvailabilityEnum;
use Ineersa\CodingAgent\Mcp\Config\McpServerDiscoveryEnum;
use Ineersa\CodingAgent\Mcp\Tool\McpToolHandler;
use Ineersa\CodingAgent\Tool\BashTool;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ToolFilterRuntimeConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;
use Ineersa\CodingAgent\Tool\ToolSurfaceModeEnum;
use Psr\Log\LoggerInterface;

/**
 * Generated context from the configuration; never connects, registers tools or reads a catalog, so it
 * lists servers without promising they are connected.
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
     * Lists the servers in scope. On the `cli` surface, with bash, `hatfield mcp` reaches every server, so
     * every one is listed. Otherwise only code mode lists servers: the `codemode` ones; with code mode on,
     * a `direct` server's tools are generated functions listed in code_mode_runtime instead, and a server
     * a client gave has no discovery setting, so it is `direct`.
     *
     * @param list<string>|null $allowedMcpTools Final scoped MCP names; null is the parent's global scope
     */
    public function build(?array $allowedMcpTools = null, bool $codeModeAllowed = true, bool $bashAllowed = true): string
    {
        $parentScope = null === $allowedMcpTools;
        // Read the existing runtime filters, not catalog readiness: for the parent, the
        // tool must actually be available, not just globally enabled.
        $cli = ToolSurfaceModeEnum::Cli === $this->toolFilters->surface && $bashAllowed
            && (!$parentScope || null !== $this->registry->toolDefinition(BashTool::NAME));
        // The registry decides in every scope: the filters hide code_mode on both surfaces, and a child's
        // list may still name it.
        $scripts = $this->codeMode->enabled && $codeModeAllowed
            && null !== $this->registry->toolDefinition(CodeModeTool::NAME);
        if (!$cli && !$scripts) {
            return '';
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
                // Every enabled alias, `direct` ones included, so that a grant's prefix matching sees them all.
                if ($server->enabled) {
                    $servers[$alias] = ['description' => $server->description ?? '', 'forAll' => McpServerAvailabilityEnum::All === $server->availability, 'listed' => McpServerDiscoveryEnum::CodeMode === $server->discovery];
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
            // Without the CLI, only `codemode` servers are listed: a `direct` server's tools are declared to the model.
            if ((!$cli && !$server['listed']) || ($parentScope && !$server['forAll'])) {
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
            $lines[] = $alias.': '.('' !== $description ? $description : ($cli ? 'run hatfield mcp describe '.$alias : 'use describeServer()'));
        }

        // The line explaining the listing appears only with servers to list.
        $how = $cli
            ? 'find their tools with `hatfield mcp search <query>` or `hatfield mcp describe <server>` in bash, and call one with `hatfield mcp <tool> --<arg> <value> …`'
            : 'code_mode scripts discover and call their permitted tools';

        return [] === $lines ? '' : "<mcp_servers>\nMCP servers in your scope; ".$how.". Servers may still be connecting.\n".implode("\n", $lines)."\n</mcp_servers>";
    }
}
