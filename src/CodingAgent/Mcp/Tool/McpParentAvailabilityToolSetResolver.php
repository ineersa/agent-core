<?php

declare(strict_types=1);

namespace Ineersa\CodingAgent\Mcp\Tool;

use Ineersa\AgentCore\Contract\Tool\ActiveToolSet;
use Ineersa\AgentCore\Contract\Tool\ToolSetResolverInterface;
use Ineersa\CodingAgent\Mcp\Config\McpConfigLoader;
use Ineersa\CodingAgent\Repository\RunRelationshipReaderInterface;

/**
 * Hides MCP tools from availability=specific servers on parent/main runs, and those of a
 * configured server taken out of the files that the catalog still lists.
 *
 * Child agent runs pass through unchanged; {@see SubagentToolSetResolver}
 * intersects the active toolset with per-child allowed_tools afterward.
 */
final readonly class McpParentAvailabilityToolSetResolver implements ToolSetResolverInterface
{
    public function __construct(
        private ToolSetResolverInterface $inner,
        private RunRelationshipReaderInterface $relationshipReader,
        private McpToolRegistrar $registrar,
        private McpConfigLoader $configLoader,
        private McpServerToolAvailability $availability,
    ) {
    }

    public function resolve(string $toolsRef, ?int $turnNo = null, ?string $runId = null): ActiveToolSet
    {
        $inner = $this->inner->resolve($toolsRef, $turnNo, $runId);

        if (null === $runId || '' === $runId) {
            return $inner;
        }

        $parentRunId = $this->relationshipReader->readParentRunId($runId);
        if (null !== $parentRunId) {
            return $inner;
        }

        $config = $this->configLoader->load();
        [$catalog] = $this->registrar->registeredCatalog($runId);
        $hidden = $this->availability->hiddenFromParentRuntimeToolNames($catalog, $config);
        if ([] === $hidden) {
            return $inner;
        }

        $hiddenLookup = array_flip($hidden);

        $toolNames = array_values(array_filter(
            $inner->toolNames,
            static fn (string $name): bool => !isset($hiddenLookup[$name]),
        ));

        $allowList = array_values(array_filter(
            $inner->allowListNames,
            static fn (string $name): bool => !isset($hiddenLookup[$name]),
        ));

        $executionModes = [];
        foreach ($inner->executionModes as $toolName => $mode) {
            if (!isset($hiddenLookup[$toolName])) {
                $executionModes[$toolName] = $mode;
            }
        }

        $timeoutSeconds = [];
        foreach ($inner->timeoutSeconds as $toolName => $seconds) {
            if (!isset($hiddenLookup[$toolName])) {
                $timeoutSeconds[$toolName] = $seconds;
            }
        }

        return new ActiveToolSet(
            toolNames: $toolNames,
            allowListNames: $allowList,
            executionModes: $executionModes,
            timeoutSeconds: $timeoutSeconds,
        );
    }
}
