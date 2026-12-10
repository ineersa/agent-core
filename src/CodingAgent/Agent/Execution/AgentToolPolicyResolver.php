<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution;

use Ineersa\AgentCore\Contract\Tool\ChildLaunchToolName;
use Ineersa\CodingAgent\Agent\Definition\AgentDefinitionDTO;
use Ineersa\CodingAgent\Agent\Tool\AgentResumeToolHandler;
use Ineersa\CodingAgent\Agent\Tool\AgentSteerTool;
use Ineersa\CodingAgent\Config\AgentsConfig;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;

/**
 * Resolves tool and MCP policy for a child agent run from frontmatter `tools` and `mcp:` selectors.
 */
final readonly class AgentToolPolicyResolver
{
    public function __construct(
        private ToolRegistryInterface $toolRegistry,
        private AgentMcpToolsResolver $mcpToolsResolver,
        private AgentsConfig $agentsConfig,
    ) {
    }

    /**
     * @return array{tools: list<string>, mcp: array{mode: string, tools: list<string>}, mcp_client_servers: array<string, string>}
     */
    public function resolve(AgentDefinitionDTO $definition, string $catalogRunId): array
    {
        $mcpResolved = $this->mcpToolsResolver->resolve($definition->tools, $catalogRunId);

        if (null === $definition->tools) {
            // activeToolNames() already includes every dynamically registered MCP tool
            // (availability=all and availability=specific). Strip the complete catalog MCP
            // runtime-name set first, then re-add only resolver-selected MCP tools (global by
            // default for omitted tools).
            $catalogMcp = array_fill_keys($mcpResolved['catalog_mcp_runtime_tools'], true);
            $tools = array_values(array_filter(
                $this->toolRegistry->activeToolNames(),
                static fn (string $name): bool => !isset($catalogMcp[$name]),
            ));
        } else {
            $tools = $mcpResolved['non_mcp_tools'];
        }

        foreach ($mcpResolved['mcp_runtime_tools'] as $mcpTool) {
            if (!\in_array($mcpTool, $tools, true)) {
                $tools[] = $mcpTool;
            }
        }

        $tools = array_values(array_filter($tools, $this->isChildEligible(...)));

        return [
            'tools' => $tools,
            'mcp' => $mcpResolved['mcp_policy'],
            'mcp_client_servers' => $mcpResolved['client_servers'],
        ];
    }

    public function isChildEligible(string $name): bool
    {
        // Explicit lists must not reintroduce descendant controls or parent-only tools.
        return !\in_array($name, [ChildLaunchToolName::SUBAGENT, AgentResumeToolHandler::NAME, AgentSteerTool::NAME], true)
            && !($this->toolRegistry->toolDefinition($name)->mainOnly ?? false)
            && !\in_array($name, $this->agentsConfig->subagentExcludedTools, true);
    }
}
