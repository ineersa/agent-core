<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;
use Psr\Log\LoggerInterface;

/**
 * Decorates CodingAgentToolSetResolver so MCP dynamic tools are
 * registered from the session catalog before the active tool
 * snapshot is built, and parent runs are not offered the tools
 * {@see McpServerToolAvailability} hides from them.
 *
 * When runId is non-empty, calls McpToolRegistrar::registerUsingCatalogFrom()
 * before delegating to the inner resolver.  Missing catalog is a
 * no-op — only tools from a successfully written catalog are
 * registered.
 *
 * This hits the critical process-local points:
 *  - LLM worker before DynamicToolDescriptionProcessor builds
 *    tool schemas for the LLM.
 *  - Command handler before LlmStepResultHandler resolves schemas
 *    and execution policies.
 *  - Tool worker allowlist path before toolbox execution.
 *
 * MCP registration failures are caught and logged — the resolver
 * contract requires returning a (possibly empty) ActiveToolSet, not
 * throwing, because MCP catalog registration is optional.  An unknown
 * run relationship is not caught: it fails the resolve.
 *
 * Child agent runs keep every registered tool; {@see SubagentToolSetResolver}
 * intersects the active toolset with per-child allowed_tools afterward.
 */
final readonly class McpCatalogRegisteringToolSetResolver implements ToolSetResolverInterface
{
    public function __construct(
        private ToolSetResolverInterface $inner,
        private McpToolRegistrar $mcpToolRegistrar,
        private RunRelationshipReaderInterface $relationshipReader,
        private McpConfigLoader $configLoader,
        private McpServerToolAvailability $availability,
        private LoggerInterface $logger,
    ) {
    }

    public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
    {
        // Register MCP tools from the session catalog only when run
        // context is available.  Missing runId means the resolver is
        // being called outside a run context (e.g. container validation);
        // MCP tools are session-scoped and not relevant there.
        if (null === $runId || '' === $runId) {
            $this->mcpToolRegistrar->clearRegistration();

            return $this->inner->resolve($toolsRef, $turnNo, $runId);
        }

        // Fails closed: a run without a known relationship cannot be
        // told apart from a parent, so it gets no tool set at all.  The
        // registry is shared, so the previous run's MCP tools are cleared
        // first: schema readers must not see them for this run.
        try {
            $parentRunId = $this->relationshipReader->readParentRunId($runId);
        } catch (\Throwable $e) {
            $this->mcpToolRegistrar->clearRegistration();

            throw $e;
        }

        try {
            $this->mcpToolRegistrar->registerUsingCatalogFrom($runId, $runId, $parentRunId);
        } catch (\Throwable $e) {
            $this->mcpToolRegistrar->clearRegistration();
            // MCP catalog registration is optional — a failure
            // here must not prevent the resolver from returning
            // a valid toolset.  Log a structured warning and
            // fall through to the inner resolver.
            $this->logger->warning(
                \sprintf(
                    'MCP tool registration failed for run "%s": %s',
                    $runId,
                    $e->getMessage(),
                ),
                [
                    'component' => 'mcp',
                    'mcp_event' => 'resolver.register_failed',
                    'event_type' => 'resolver.register_failed',
                    'run_id' => $runId,
                    'session_id' => $runId,
                    'error_class' => $e::class,
                    'error_message' => $e->getMessage(),
                ],
            );
        }

        $toolSet = $this->inner->resolve($toolsRef, $turnNo, $runId);

        return null === $parentRunId ? $this->withoutParentHiddenTools($toolSet, $runId) : $toolSet;
    }

    /**
     * Drop the tools hidden from parent runs from all four tool lists.
     */
    private function withoutParentHiddenTools(ActiveToolSet $toolSet, string $runId): ActiveToolSet
    {
        [$catalog] = $this->mcpToolRegistrar->registeredCatalog($runId);
        $hidden = array_flip($this->availability->hiddenFromParentRuntimeToolNames($catalog, $this->configLoader->load()));
        if ([] === $hidden) {
            return $toolSet;
        }

        $visible = static fn (int|string $name): bool => !isset($hidden[$name]);

        return new ActiveToolSet(
            toolNames: array_values(array_filter($toolSet->toolNames, $visible)),
            allowListNames: array_values(array_filter($toolSet->allowListNames, $visible)),
            executionModes: array_filter($toolSet->executionModes, $visible, \ARRAY_FILTER_USE_KEY),
            timeoutSeconds: array_filter($toolSet->timeoutSeconds, $visible, \ARRAY_FILTER_USE_KEY),
        );
    }
}
