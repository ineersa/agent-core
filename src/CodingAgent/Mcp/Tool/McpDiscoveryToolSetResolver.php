<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeUnsupportedTools;
use Ineersa\CodingAgent\Tool\CodeModeTool;

/**
 * Switches the provider-facing tool surface when code_mode is in the tool set.
 *
 * The model then sees only the direct tools; every other tool, MCP tools of any
 * discovery setting included, stays executable and is reached from scripts as
 * a function or through tool(). Code mode is absent from the set when it is off,
 * including when no PHP CLI can run it, so the surface is unchanged then.
 */
final readonly class McpDiscoveryToolSetResolver implements ToolSetResolverInterface
{
    public function __construct(private ToolSetResolverInterface $inner)
    {
    }

    public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
    {
        // Child scope may use provider-visible names to intersect its extension allowlist.
        // The switch is a presentation decision and must run after that authorization step.
        $active = $this->inner->resolve($toolsRef, $turnNo, $runId);

        if (!\in_array(CodeModeTool::NAME, $active->toolNames, true)
            || !\in_array(CodeModeTool::NAME, $active->allowListNames, true)) {
            return $active;
        }

        return new ActiveToolSet(
            toolNames: array_values(array_filter($active->toolNames, CodeModeUnsupportedTools::isDirect(...))),
            allowListNames: $active->allowListNames,
            executionModes: $active->executionModes,
            timeoutSeconds: $active->timeoutSeconds,
        );
    }
}
