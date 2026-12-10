<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Agent\Execution;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\CodingAgent\Agent\Tool\AgentCancelTool;
use Ineersa\CodingAgent\Agent\Tool\AgentSteerTool;
use Ineersa\CodingAgent\Agent\Tool\NotifyParentTool;
use Ineersa\CodingAgent\Tool\ToolRegistryInterface;

/**
 * Decorates the normal ToolSetResolver chain with per-run tool policy
 * filtering for child agent runs.
 *
 * When RunStarted launch metadata identifies a child run, this resolver:
 *  1. Reads immutable RunStarted metadata via RunStartedMetadataReader
 *     (hot child/parent classification uses RunRelationshipReader elsewhere).
 *  2. Extracts the resolved tool policy from
 *     metadata.tools_scope.allowed_tools.
 *  3. Intersects the inner resolver's ActiveToolSet with the child's
 *     allowed tools — both toolNames and allowListNames.
 *  4. Drops tools owned by extensions outside metadata.extensions.
 *  5. Filters executionModes to only include entries for tools that
 *     remain after intersection.
 *
 * Parent runs and runs without recorded child policy cannot expose the
 * child-only notify_parent tool. Child policy cannot expose parent controls.
 *
 * This approach avoids mutating the global ToolRegistry and naturally
 * supports concurrent runs with different policies.
 */
final readonly class SubagentToolSetResolver implements ToolSetResolverInterface
{
    public function __construct(
        private ToolSetResolverInterface $inner,
        private RunStartedMetadataReader $metadataReader,
        private ToolRegistryInterface $toolRegistry,
    ) {
    }

    public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
    {
        $inner = $this->inner->resolve($toolsRef, $turnNo, $runId);

        if (null === $runId || '' === $runId) {
            return $inner;
        }

        $allowedTools = $this->metadataReader->readAllowedTools($runId);

        return $this->applyScope($inner, $allowedTools, null === $allowedTools ? null : $this->metadataReader->readAllowedExtensions($runId));
    }

    /**
     * Resolve a run's tool set from its launch scope, before the run's
     * run_started metadata or relationship exists, with the rules
     * {@see resolve()} applies once they do. The run's system prompt is built
     * from it.
     *
     * @param list<string>|null $allowedTools      the child's tools_scope.allowed_tools; null for a top-level run
     * @param list<string>|null $allowedExtensions the child's extensions
     */
    public function resolveForLaunch(string $toolsRef, ?array $allowedTools, ?array $allowedExtensions): ActiveToolSet
    {
        return $this->applyScope($this->inner->resolve($toolsRef), $allowedTools, $allowedExtensions);
    }

    /**
     * @param list<string>|null $allowedTools      null for a run without recorded child policy
     * @param list<string>|null $allowedExtensions
     */
    private function applyScope(ActiveToolSet $inner, ?array $allowedTools, ?array $allowedExtensions): ActiveToolSet
    {
        if (null === $allowedTools) {
            // Only a recorded child can address a runtime-derived parent.
            return new ActiveToolSet(
                toolNames: array_values(array_diff($inner->toolNames, [NotifyParentTool::NAME])),
                allowListNames: array_values(array_diff($inner->allowListNames, [NotifyParentTool::NAME])),
                executionModes: array_diff_key($inner->executionModes, [NotifyParentTool::NAME => true]),
                timeoutSeconds: array_diff_key($inner->timeoutSeconds, [NotifyParentTool::NAME => true]),
            );
        }

        return $this->filterForChild($inner, $allowedTools, $allowedExtensions);
    }

    /**
     * The child tool policy: the inner set narrowed to the child's allowed
     * tools and extensions.
     *
     * @param list<string>      $allowedTools
     * @param list<string>|null $allowedExtensions
     */
    private function filterForChild(ActiveToolSet $inner, array $allowedTools, ?array $allowedExtensions): ActiveToolSet
    {
        // Stored child metadata cannot override the parent-only control boundary.
        $allowedTools = array_values(array_diff($allowedTools, [AgentSteerTool::NAME, AgentCancelTool::NAME]));

        // Intersect the inner toolset with the child's allowed tools.
        $allowedLookup = array_flip($allowedTools);

        $filteredToolNames = array_values(
            array_intersect($inner->toolNames, $allowedTools),
        );

        $filteredAllowList = array_values(
            array_intersect($inner->allowListNames, $allowedTools),
        );

        // Drop tools owned by extensions not in the child's effective allowlist.
        // Built-in tools (no extension owner) stay; only extension-owned tools filter.
        if (null !== $allowedExtensions) {
            $extensionAllowed = array_fill_keys($allowedExtensions, true);
            $ownerAllowed = function (string $name) use ($extensionAllowed): bool {
                $definition = $this->toolRegistry->toolDefinition($name);
                if (null === $definition) {
                    // Built-in/dynamic tools not currently visible, or unknown names:
                    // keep the prior tools_scope decision.
                    return true;
                }
                $owner = $definition->extensionOwnerClass;

                return null === $owner || isset($extensionAllowed[$owner]);
            };
            $filteredToolNames = array_values(array_filter($filteredToolNames, $ownerAllowed));
            // Filter the allowlist on its own: script-only tools are executable
            // without a provider schema, so they are absent from toolNames.
            $filteredAllowList = array_values(array_filter($filteredAllowList, $ownerAllowed));
            $allowedLookup = array_flip($filteredAllowList);
        }

        // Filter executionModes to only include tools that remain after
        // intersection — not stale modes for removed tools.
        $filteredExecutionModes = [];
        foreach ($inner->executionModes as $toolName => $mode) {
            if (isset($allowedLookup[$toolName])) {
                $filteredExecutionModes[$toolName] = $mode;
            }
        }

        $filteredTimeoutSeconds = [];
        foreach ($inner->timeoutSeconds as $toolName => $seconds) {
            if (isset($allowedLookup[$toolName])) {
                $filteredTimeoutSeconds[$toolName] = $seconds;
            }
        }

        return new ActiveToolSet(
            toolNames: $filteredToolNames,
            allowListNames: $filteredAllowList,
            executionModes: $filteredExecutionModes,
            timeoutSeconds: $filteredTimeoutSeconds,
        );
    }
}
