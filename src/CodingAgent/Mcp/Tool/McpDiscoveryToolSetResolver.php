<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\CodingAgent\Extension\ExtensionToolHandlerAdapter;
use Ineersa\CodingAgent\Mcp\Config\McpServerDiscoveryEnum;
use Ineersa\CodingAgent\Tool\CodeMode\CodeModeUnsupportedTools;
use Ineersa\CodingAgent\Tool\CodeModeTool;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;

/**
 * Switches the provider-facing tool surface when code_mode is in the tool set.
 *
 * The model then sees only the direct tools, the MCP tools of `direct` servers
 * among them. Scripts reach the tools with a function, and MCP tools of any
 * discovery setting through mcp_tool(). A
 * built-in tool with neither role (edit) leaves a model step's execution
 * allowlist too. Extension tools stay in it: their extensions may still invoke
 * them, and an extension's own invocation ('registered') keeps every tool. Code mode is absent from the set when it is off,
 * including when no PHP CLI can run it, so the surface is unchanged then.
 */
final readonly class McpDiscoveryToolSetResolver implements ToolSetResolverInterface
{
    private const string REGISTERED = 'registered';

    public function __construct(
        private ToolSetResolverInterface $inner,
        private ToolRegistryInterface $registry,
    ) {
    }

    public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
    {
        // Child scope may use provider-visible names to intersect its extension allowlist.
        // The switch is a presentation decision and must run after that authorization step.
        $resolved = $this->inner->resolve($toolsRef, $turnNo, $runId);
        $surface = self::surface($resolved);
        if ($surface === $resolved) {
            return $resolved;
        }
        // The MCP tools of a `direct` server stay provider tools, from the set each request resolves for its run;
        // `codemode` servers are reached through mcp_tool() and the discovery helpers.
        $toolNames = array_values(array_filter($resolved->toolNames, fn (string $name): bool => \in_array($name, $surface->toolNames, true) || $this->isDirectMcpTool($name)));

        return new ActiveToolSet(
            toolNames: $toolNames,
            // An extension's own invocation resolves 'registered' and may still run every tool of the run, edit
            // included. The model is held to the surface by ProviderToolSurfaceSubscriber, and scripts reach only
            // functions and MCP tools, so only a model step's tool set needs the narrower allowlist.
            allowListNames: self::REGISTERED === $toolsRef
                ? $resolved->allowListNames
                : array_values(array_filter($resolved->allowListNames, fn (string $name): bool => $this->hasCodeModeRole($name, $toolNames))),
            executionModes: $resolved->executionModes,
            timeoutSeconds: $resolved->timeoutSeconds,
        );
    }

    /**
     * The code-mode switch of the built-in tools on a resolved set. A run's
     * system prompt applies it too, so its tool list matches the tools its
     * requests declare; MCP tools, registered once discovery ends, are not in
     * a launch-time set.
     */
    public static function surface(ActiveToolSet $active): ActiveToolSet
    {
        if (!\in_array(CodeModeTool::NAME, $active->toolNames, true)
            || !\in_array(CodeModeTool::NAME, $active->allowListNames, true)) {
            return $active;
        }

        return new ActiveToolSet(
            toolNames: CodeModeUnsupportedTools::providerSurface($active->toolNames),
            allowListNames: $active->allowListNames,
            executionModes: $active->executionModes,
            timeoutSeconds: $active->timeoutSeconds,
        );
    }

    private function isDirectMcpTool(string $name): bool
    {
        $handler = $this->registry->toolDefinition($name)?->handler;

        return $handler instanceof McpToolHandler && McpServerDiscoveryEnum::Direct === $handler->discovery;
    }

    /** @param list<string> $offered */
    private function hasCodeModeRole(string $name, array $offered): bool
    {
        if (\in_array($name, $offered, true)) {
            return true;
        }
        $definition = $this->registry->toolDefinition($name);

        return null === $definition || $definition->handler instanceof ExtensionToolHandlerAdapter
            || null !== $definition->runtimeDefinition || $definition->handler instanceof McpToolHandler;
    }
}
